<?php

declare(strict_types=1);

namespace Stapleport\Collect;

use Craft;
use craft\commerce\base\RequestResponseInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\payments\BasePaymentForm;
use craft\commerce\models\payments\OffsitePaymentForm;
use craft\commerce\models\PaymentSource;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Payments;
use craft\helpers\App;
use craft\web\Response;
use Throwable;
use yii\base\NotSupportedException;

final class Gateway extends \craft\commerce\base\Gateway
{
    private static ?string $confirmed = null;
    private static ?EPay $confirmingClient = null;

    public static function displayName(): string { return 'Stapleport Collect'; }
    public function getPaymentTypeOptions(): array { return ['purchase' => 'Purchase']; }
    public function getPaymentFormModel(): BasePaymentForm { return new OffsitePaymentForm(); }

    private static function client(bool $previous = false): EPay
    {
        $site = (string)App::env('STAPLEPORT_SITE');
        EPay::check(!parse_url($site, PHP_URL_PATH));
        $prefix = $previous ? 'STAPLEPORT_PREVIOUS_' : 'STAPLEPORT_';

        return new EPay(
            (string)App::env($prefix.'NETWORK'),
            (string)App::env($prefix.'PID'),
            (string)App::env($prefix.'KEY'),
            (string)App::env($prefix.'ORIGIN'),
            $site.'/actions/stapleport-collect/payment/notify',
            $site.'/actions/stapleport-collect/payment/back',
            static function (string $url, array $fields): array {
                $http = Craft::createGuzzleClient([
                    'allow_redirects' => false, 'verify' => true,
                    'connect_timeout' => 2, 'timeout' => 5,
                ]);
                $response = $http->post($url, ['form_params' => $fields]);
                EPay::check($response->getStatusCode() === 200);
                return json_decode((string)$response->getBody(), true, 16, JSON_THROW_ON_ERROR);
            },
        );
    }

    public function getPaymentFormHtml(array $params): ?string
    {
        return App::env('STAPLEPORT_NETWORK') === 'bsc'
            ? '<p>Pay USDT on BNB Smart Chain (56). 1 USD = 1 USDT. EUR orders use the store’s USD quote. Network fees apply. Refunds are manual.</p>'
            : '<p>TEST ONLY. Use test USDSP on Stapleport Testnet (78756). No fulfillment. Never send real funds.</p>';
    }

    public function availableForUseWithOrder(Order $order): bool
    {
        try {
            self::client();
            return in_array($order->currency, ['USD', 'EUR'], true) && $order->paymentCurrency === 'USD'
                && !$order->isCompleted && parent::availableForUseWithOrder($order);
        } catch (Throwable) {
            return false;
        }
    }

    private static function snapshot(Transaction $tx, EPay $client): string
    {
        $order = $tx->getOrder();
        EPay::check($order && !$order->isCompleted && !$order->datePaid && !$order->orderStatusId && $order->id && $order->number
            && $tx->orderId === $order->id && $tx->gatewayId === $order->gatewayId
            && $tx->type === 'purchase' && !$tx->parentId && $tx->getGateway() instanceof self
            && in_array($order->currency, ['USD', 'EUR'], true) && $order->paymentCurrency === 'USD'
            && $tx->currency === $order->currency && $tx->paymentCurrency === 'USD'
            && $order->getTotalPrice() === $tx->amount && $order->getOutstandingBalance() === $tx->amount
            && $tx->paymentRate > 0 && is_finite($tx->paymentRate)
            && ($tx->currency !== 'USD' || $tx->amount === $tx->paymentAmount));
        $payment = EPay::amount((string)$tx->paymentAmount);
        EPay::check((float)$payment === $tx->paymentAmount);
        $amount = EPay::amount((string)$tx->amount);
        EPay::check((float)$amount === $tx->amount);
        $items = [];
        foreach ($order->getLineItems() as $item) {
            $items[] = [$item->purchasableId, $item->sku, $item->qty, $item->getTotal(), $item->options, $item->note];
        }

        return $client->network.'-'.hash('sha256', json_encode([
            $client->origin, $client->pid, $order->id, $order->number, $tx->gatewayId,
            $tx->currency, $amount, $payment, $tx->paymentRate, $items,
        ], JSON_THROW_ON_ERROR));
    }

    public function purchase(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface
    {
        $ownsLock = false;
        try {
            $request = Craft::$app->getRequest();
            EPay::check($request->getIsSecureConnection() && $this->getIsFrontendEnabled() === true);
            $client = self::client();
            $order = $transaction->getOrder();
            EPay::check($order && $order->number && $order->id);
            $mutex = Craft::$app->getMutex();
            $lock = 'order:'.$order->number;
            if (!$mutex->isAcquired($lock)) {
                EPay::check($mutex->acquire($lock, 2));
                $ownsLock = true;
            }
            $code = self::snapshot($transaction, $client);
            EPay::check(self::uniqueCheckout($transaction));
            if ($transaction->currency === 'EUR') {
                $commerce = Commerce::getInstance();
                $converted = $commerce->getPaymentCurrencies()->convertAmount(
                    $commerce->getCurrencies()->getTeller('EUR')->convertToMoney($transaction->amount),
                    'USD', $order->getStore()->id,
                );
                EPay::check($converted->equals($commerce->getCurrencies()->getTeller('USD')->convertToMoney($transaction->paymentAmount)));
            }
            $invoice = $client->create($transaction->hash, EPay::amount((string)$transaction->paymentAmount), $request->getUserIP());
            if ($ownsLock) {
                $payments = Commerce::getInstance()->getPayments();
                $release = static function ($event) use (&$release, $payments, $transaction, $mutex, $lock): void {
                    if ($event->transaction === $transaction) {
                        $payments->off(Payments::EVENT_AFTER_PROCESS_PAYMENT, $release);
                        $mutex->release($lock);
                    }
                };
                $payments->on(Payments::EVENT_AFTER_PROCESS_PAYMENT, $release);
                $ownsLock = false;
            }
            return new Result($code, 'Awaiting '.strtoupper($client->asset), $invoice['trade_no'], $invoice['payurl']);
        } catch (Throwable) {
            return new Result('unavailable', 'Could not open another Stapleport checkout. Do not pay twice. Contact the store before retrying.');
        } finally {
            if ($ownsLock) {
                $mutex->release($lock);
            }
        }
    }

    private static function uniqueCheckout(Transaction $transaction): bool
    {
        foreach (Commerce::getInstance()->getTransactions()->getAllTransactionsByOrderId($transaction->orderId) as $other) {
            if ($other->hash !== $transaction->hash && !$other->parentId && $other->type === 'purchase'
                && $other->status === 'redirect' && $other->getGateway() instanceof self) {
                return false;
            }
        }
        return true;
    }

    private static function incoming(string $message, bool $checkout): array
    {
        foreach ([false, true] as $previous) {
            try {
                $client = self::client($previous);
                $fields = $checkout ? $client->checkout($message) : $client->notification($message);
                return [$client, $fields];
            } catch (\UnexpectedValueException) {
            }
        }
        throw new \UnexpectedValueException('Collect validation failed.');
    }

    public static function payable(string $body): bool
    {
        [$client, $fields] = self::incoming($body, true);
        $transactions = Commerce::getInstance()->getTransactions();
        $tx = $transactions->getTransactionByHash($fields['out_trade_no']);
        EPay::check($tx !== null);
        $order = $tx->getOrder();
        if (!$order || !$order->number) {
            return false;
        }
        $mutex = Craft::$app->getMutex();
        $lock = 'order:'.$order->number;
        EPay::check($mutex->acquire($lock, 2));
        try {
            $tx = $transactions->getTransactionByHash($fields['out_trade_no']);
            return $tx && $tx->status === 'redirect' && $tx->reference === $fields['trade_no']
                && $tx->getGateway() instanceof self && $tx->getGateway()->getIsFrontendEnabled() === true
                && !$transactions->isTransactionSuccessful($tx) && self::uniqueCheckout($tx)
                && EPay::amount((string)$tx->paymentAmount) === $fields['money']
                && $tx->code === self::snapshot($tx, $client);
        } catch (\UnexpectedValueException) {
            return false;
        } finally {
            $mutex->release($lock);
        }
    }

    public static function notify(string $query): bool
    {
        [$client, $fields] = self::incoming($query, false);
        $commerce = Commerce::getInstance();
        $transactions = $commerce->getTransactions();
        $tx = $transactions->getTransactionByHash($fields['out_trade_no']);
        EPay::check($tx && $tx->getGateway() instanceof self && $tx->reference === $fields['trade_no']
            && $tx->status === 'redirect' && EPay::amount((string)$tx->paymentAmount) === $fields['money']);
        $number = $tx->getOrder()?->number;
        EPay::check((bool)$number);
        $lock = 'order:'.$number;
        $mutex = Craft::$app->getMutex();
        EPay::check($mutex->acquire($lock, 2));
        try {
            $tx = $transactions->getTransactionByHash($fields['out_trade_no']);
            if ($transactions->isTransactionSuccessful($tx)) {
                return $tx->getOrder()->isCompleted && $tx->getOrder()->datePaid !== null;
            }
            EPay::check($tx->code === self::snapshot($tx, $client));
            $client->confirm($tx->hash, $tx->reference, $fields['money']);
            self::$confirmed = $tx->hash;
            self::$confirmingClient = $client;
            $error = null;
            return $commerce->getPayments()->completePayment($tx, $error);
        } finally {
            self::$confirmed = null;
            self::$confirmingClient = null;
            $mutex->release($lock);
        }
    }

    public function completePurchase(Transaction $transaction): RequestResponseInterface
    {
        if (self::$confirmed !== null && self::$confirmed === $transaction->hash && self::$confirmingClient
            && $transaction->code === self::snapshot($transaction, self::$confirmingClient)) {
            return new Result('paid', 'USDT payment confirmed', $transaction->reference);
        }
        return new Result('unverified', 'Payment has not been verified.');
    }

    public function supportsCompletePurchase(): bool { return true; }
    public function supportsPurchase(): bool { return true; }
    public function supportsAuthorize(): bool { return false; }
    public function supportsCapture(): bool { return false; }
    public function supportsCompleteAuthorize(): bool { return false; }
    public function supportsPaymentSources(): bool { return false; }
    public function supportsRefund(): bool { return false; }
    public function supportsPartialRefund(): bool { return false; }
    public function supportsPartialPayment(): bool { return false; }
    public function supportsWebhooks(): bool { return false; }
    public function cpPaymentsEnabled(): bool { return false; }

    public function authorize(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface { throw new NotSupportedException(); }
    public function capture(Transaction $transaction, string $reference): RequestResponseInterface { throw new NotSupportedException(); }
    public function completeAuthorize(Transaction $transaction): RequestResponseInterface { throw new NotSupportedException(); }
    public function createPaymentSource(BasePaymentForm $sourceData, int $customerId): PaymentSource { throw new NotSupportedException(); }
    public function deletePaymentSource(string $token): bool { throw new NotSupportedException(); }
    public function refund(Transaction $transaction): RequestResponseInterface { throw new NotSupportedException(); }
    public function processWebHook(): Response { throw new NotSupportedException(); }
}
