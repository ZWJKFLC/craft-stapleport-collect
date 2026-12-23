<?php

declare(strict_types=1);

use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\errors\PaymentException;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin as Commerce;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Stapleport\Collect\EPay;
use Stapleport\Collect\Gateway;

if (PHP_SAPI !== 'cli' || getenv('COLLECT_DISPOSABLE_STORE') !== '1') {
    exit(1);
}

define('CRAFT_BASE_PATH', getcwd());
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'shop.example.org';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = 443;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd().'/web/index.php';

require 'vendor/autoload.php';
$app = require 'vendor/craftcms/cms/bootstrap/web.php';
$env = static function (string $name, string $value): void {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv($name.'='.$value);
};
$key = bin2hex(random_bytes(32));
$trade = bin2hex(random_bytes(16));
$currency = getenv('COLLECT_EURO_STORE') === '1' ? 'EUR' : 'USD';
$payment = $currency === 'EUR' ? '1.08' : '0.96';
$env('STAPLEPORT_SITE', 'https://shop.example.org');
$config = ['NETWORK'=>'bsc', 'ORIGIN'=>'https://pay.example.org', 'PID'=>'1234', 'KEY'=>$key];
foreach ($config as $name => $value) {
    $env('STAPLEPORT_'.$name, $value);
}

$calls = [];
$handler = static function ($request) use (&$calls, $trade, $payment): FulfilledPromise {
    $calls[] = (string)$request->getUri();
    parse_str((string)$request->getBody(), $fields);
    EPay::check($fields['pid'] === '1234' && ($fields['money'] ?? $payment) === $payment);
    $payload = match ((string)$request->getUri()) {
        'https://pay.example.org/mapi.php' => [
            'checkout_check'=>true, 'payurl'=>'https://pay.example.org/pay/'.$trade,
        ],
        'https://pay.example.org/api.php' => [
            'status'=>1, 'collect_status'=>'paid', 'name'=>'Commerce order', 'pid'=>1234,
            'out_trade_no'=>$fields['out_trade_no'], 'money'=>$payment, 'type'=>'usdt', 'currency'=>'USDT', 'network'=>'bsc',
        ],
        default => throw new LogicException('Unexpected HTTP request.'),
    };
    return new FulfilledPromise(new Response(200, [], json_encode(['code'=>1, 'trade_no'=>$trade] + $payload, JSON_THROW_ON_ERROR)));
};
Craft::$container->set(Client::class, static fn() => new Client(['handler'=>$handler]));

$db = $app->getDb();
$rollback = $db->beginTransaction();
try {
    $commerce = Commerce::getInstance();
    $gateway = $commerce->getGateways()->getGatewayById(2);
    EPay::check($gateway instanceof Gateway);
    $order = new Order([
        'number'=>bin2hex(random_bytes(16)), 'storeId'=>1, 'gatewayId'=>2, 'email'=>'test@example.org',
        'currency'=>$currency, 'paymentCurrency'=>'USD',
    ]);
    $item = new LineItem([
        'type'=>LineItemType::Custom, 'qty'=>1, 'price'=>0.96, 'description'=>'Acceptance', 'sku'=>'ACCEPT',
        'isShippable'=>false, 'isTaxable'=>false, 'taxCategoryId'=>1, 'shippingCategoryId'=>1,
    ]);
    $item->setOrder($order);
    $order->addLineItem($item);
    EPay::check($app->getElements()->saveElement($order) && $gateway->availableForUseWithOrder($order));
    $commerce->getPayments()->processPayment($order, $gateway->getPaymentFormModel(), $redirect, $tx);
    EPay::check($tx->status === 'redirect' && $redirect === 'https://pay.example.org/pay/'.$trade);
    EPay::check(!$gateway->completePurchase($tx)->isSuccessful() && !$app->getMutex()->isAcquired('order:'.$order->number));
    $transactions = $commerce->getTransactions();
    try {
        $commerce->getPayments()->processPayment($order, $gateway->getPaymentFormModel(), $retry, $duplicate);
        throw new LogicException('Duplicate checkout opened.');
    } catch (PaymentException) {
        EPay::check($duplicate->status === 'failed' && !$retry && count($calls) === 1);
    }

    $signed = static function (bool $checkout, ?string $money = null) use ($tx, $key, $trade, $payment): string {
        $money ??= $payment;
        $raw = 'money='.$money.($checkout ? '' : '&name=Commerce order').'&out_trade_no='.$tx->hash.'&pid=1234&trade_no='.$trade
            .'&trade_status='.($checkout ? 'CHECKOUT' : 'TRADE_SUCCESS').'&type=usdt';
        return str_replace(' ', '+', $raw).'&sign_type=MD5&sign='.md5($raw.$key);
    };
    $preflight = $signed(true);
    $app->getRequest()->setRawBody($preflight);
    $app->getRequest()->getHeaders()->set('X-Collect-Checkout', '1');
    $app->getRequest()->setIsConsoleRequest(false);
    $app->getPlugins()->getPlugin('stapleport-collect')->controllerNamespace = 'Stapleport\Collect\controllers';
    $response = $app->runAction('stapleport-collect/payment/checkout');
    EPay::check($response->getStatusCode() === 200 && $response->data === 'payable'
        && $response->getHeaders()->get('Cache-Control') === 'private, no-store');
    EPay::check(!Gateway::payable($signed(true, '0.97')));
    $lock = 'order:'.$order->number;
    EPay::check($app->getMutex()->acquire($lock));
    try {
        Gateway::payable($preflight);
        throw new LogicException('Checkout accepted during order edit.');
    } catch (UnexpectedValueException) {
        EPay::check($app->getMutex()->isAcquired($lock));
    } finally {
        $app->getMutex()->release($lock);
    }
    $changes = ['gatewayId'=>[1, 2], 'isCompleted'=>[1, 0], 'currency'=>[$currency === 'EUR' ? 'USD' : 'EUR', $currency]];
    if ($currency === 'EUR') {
        $changes['paymentCurrency'] = ['EUR', 'USD'];
    }
    foreach ($changes as $column => [$changed, $original]) {
        $db->createCommand()->update('{{%commerce_orders}}', [$column=>$changed], ['id'=>$order->id])->execute();
        EPay::check(!Gateway::payable($preflight));
        $db->createCommand()->update('{{%commerce_orders}}', [$column=>$original], ['id'=>$order->id])->execute();
    }
    $db->createCommand()->update('{{%commerce_lineitems}}', ['qty'=>2], ['orderId'=>$order->id])->execute();
    EPay::check(!Gateway::payable($preflight));
    $db->createCommand()->update('{{%commerce_lineitems}}', ['qty'=>1], ['orderId'=>$order->id])->execute();
    EPay::check(Gateway::payable($preflight) && count($calls) === 1);

    $switch = $db->beginTransaction();
    try {
        $db->createCommand()->update('{{%commerce_orders}}', ['gatewayId'=>1], ['id'=>$order->id])->execute();
        $switched = $commerce->getOrders()->getOrderById($order->id);
        EPay::check($switched->getGateway() instanceof Dummy);
        $form = $switched->getGateway()->getPaymentFormModel();
        $form->number = '4242424242424242';
        $commerce->getPayments()->processPayment($switched, $form, $dummyRedirect, $dummy);
        EPay::check($dummy->status === 'success' && !Gateway::payable($preflight) && count($calls) === 1);
        try {
            Gateway::notify($signed(false));
            throw new LogicException('Accepted callback after switching gateway.');
        } catch (UnexpectedValueException) {
            EPay::check(count($calls) === 1);
        }
    } finally {
        $switch->rollBack();
    }

    $env('STAPLEPORT_NETWORK', 'sp-testnet');
    $env('STAPLEPORT_PID', '9876');
    $env('STAPLEPORT_KEY', bin2hex(random_bytes(32)));
    $env('STAPLEPORT_ORIGIN', 'https://new.example.org');
    try {
        Gateway::payable($preflight);
        throw new LogicException('Retired configuration still accepts checkout.');
    } catch (UnexpectedValueException) {
    }
    foreach ($config as $name => $value) {
        $env('STAPLEPORT_PREVIOUS_'.$name, $value);
    }
    EPay::check(Gateway::payable($preflight));
    EPay::check(Gateway::notify($signed(false)) && Gateway::notify($signed(false)) && count($calls) === 2);
    EPay::check(!Gateway::payable($preflight));
    $paid = $transactions->getTransactionByHash($tx->hash)->getOrder();
    $success = array_filter($transactions->getAllTransactionsByOrderId($order->id), static fn($row) => $row->status === 'success');
    EPay::check($paid->isCompleted && $paid->datePaid && count($success) === 1);
    echo "PASS Craft $currency redirect, repeat, preflight, gateway, completion, currency, cart edit, rotation and replay\n";
} catch (Throwable $e) {
    $error = $e->getMessage().' '.basename($e->getFile()).':'.$e->getLine();
    foreach (array_slice($e->getTrace(), 0, 4) as $frame) {
        $error .= ' '.basename($frame['file'] ?? '').':'.($frame['line'] ?? '');
    }
    echo $error.PHP_EOL;
} finally {
    $rollback->rollBack();
}
exit(isset($error) ? 1 : 0);
