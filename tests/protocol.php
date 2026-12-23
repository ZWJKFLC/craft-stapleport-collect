<?php

use Stapleport\Collect\EPay;

require __DIR__.'/../src/EPay.php';

function rejects(Closure $scenario): void
{
    try {
        $scenario();
    } catch (UnexpectedValueException) {
        return;
    }

    throw new RuntimeException('Accepted invalid input');
}

$key = bin2hex(random_bytes(32));
$reference = bin2hex(random_bytes(16));
$trade = bin2hex(random_bytes(16));
$origin = 'https://pay.example.org';
$notify = 'https://store.example.org/stapleport/notify';
$back = 'https://store.example.org/stapleport/return';
$paid = [
    'code' => 1, 'status' => 1, 'collect_status' => 'paid', 'type' => 'usdt',
    'currency' => 'USDT', 'network' => 'bsc', 'pid' => 1234, 'name' => 'Commerce order',
    'money' => '12.50', 'out_trade_no' => $reference, 'trade_no' => $trade,
];
$response = $paid;
$post = static function (string $url, array $fields) use (&$response, $reference, $trade, $key): array {
    if (str_ends_with($url, '/api.php')) {
        EPay::check(! isset($fields['key']) && $fields['sign_type'] === 'MD5'
            && $fields['sign'] === md5("act=order&out_trade_no=$reference&pid=1234&trade_no=$trade".$key));
    }

    return $response;
};
$gateway = new EPay('bsc', '1234', $key, $origin, $notify, $back, $post);
$test = new EPay('sp-testnet', '1234', $key, $origin, $notify, $back, $post);
$callback = "money=12.50&name=Commerce order&out_trade_no=$reference&pid=1234&trade_no=$trade&trade_status=TRADE_SUCCESS&type=usdt";
$query = str_replace(' ', '+', $callback).'&sign_type=MD5&sign='.md5($callback.$key);
EPay::check($gateway->notification($query)['trade_no'] === $trade);
$gateway->confirm($reference, $trade, '12.50');
rejects(fn () => $test->notification($query));
rejects(fn () => $test->confirm($reference, $trade, '12.50'));
rejects(fn () => $gateway->notification($query.'&pid=1234'));
rejects(fn () => $gateway->notification($query.'&other=1'));
rejects(fn () => $gateway->notification(str_replace('12.50', '12.51', $query)));
rejects(fn () => new EPay('bsc', '1234', $key, 'http://pay.example.org', $notify, $back, $post));
foreach ([
    'code' => -1, 'pid' => 1235, 'network' => 'sp-testnet', 'currency' => 'USDSP',
    'type' => 'usdsp', 'money' => '12.500', 'status' => 0, 'collect_status' => 'test_paid',
    'trade_no' => $reference, 'out_trade_no' => $trade, 'name' => 'Other order',
] as $field => $wrong) {
    $response = [$field => $wrong] + $paid;
    rejects(fn () => $gateway->confirm($reference, $trade, '12.50'));
}
$checkout = "money=12.50&out_trade_no=$reference&pid=1234&trade_no=$trade&trade_status=CHECKOUT&type=usdt";
$preflight = $checkout.'&sign_type=MD5&sign='.md5($checkout.$key);
EPay::check($gateway->checkout($preflight)['trade_no'] === $trade);
rejects(fn () => $gateway->notification($preflight));
rejects(fn () => $gateway->checkout($query));
rejects(fn () => $gateway->checkout($preflight.'&pid=1234'));
rejects(fn () => $gateway->checkout(str_replace('12.50', '11.50', $preflight)));
rejects(fn () => $test->checkout($preflight));
$sandbox = str_replace('=usdt', '=usdsp', $checkout);
EPay::check($test->checkout($sandbox.'&sign_type=MD5&sign='.md5($sandbox.$key))['type'] === 'usdsp');
$response = ['code' => 1, 'trade_no' => $trade, 'payurl' => $origin.'/pay/'.$trade];
rejects(fn () => $gateway->create($reference, '12.50', '127.0.0.1'));
$response['checkout_check'] = true;
EPay::check($gateway->create($reference, '12.50', '127.0.0.1')['trade_no'] === $trade);
$response['payurl'] = 'https://pay.example.org.evil.example/pay/'.$trade;
rejects(fn () => $gateway->create($reference, '12.50', '127.0.0.1'));
foreach (['', '0', '0.00', '-1.00', '1.001', '1e4', '1.00 ', '01', '1000000000000'] as $bad) {
    rejects(fn () => EPay::amount($bad));
}
EPay::check(EPay::amount('12.5000') === '12.50');
echo "PASS signatures, signed lookup, exact amounts, callback validation and test isolation\n";
