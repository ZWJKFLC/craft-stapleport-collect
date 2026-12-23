<?php

declare(strict_types=1);

namespace Stapleport\Collect;

use Closure;
use UnexpectedValueException;

final readonly class EPay
{
    public string $asset;

    public function __construct(
        public string $network,
        public string $pid,
        private string $key,
        public string $origin,
        private string $notify,
        private string $back,
        private Closure $post,
    ) {
        self::check(in_array($network, ['sp-testnet', 'bsc'], true));
        self::check((bool) preg_match('/^[1-9][0-9]{0,11}$/D', $pid));
        self::check((bool) preg_match('/^[!-~]{32,128}$/D', $key));
        foreach ([$origin, $notify, $back] as $url) {
            self::check((bool) preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}(/[a-zA-Z0-9._/-]+)?$~D', $url));
            self::check((bool) filter_var($url, FILTER_VALIDATE_URL));
        }
        self::check(! parse_url($origin, PHP_URL_PATH) && $notify !== $back);
        $this->asset = $network === 'bsc' ? 'usdt' : 'usdsp';
    }

    public static function amount(string $amount): string
    {
        self::check((bool) preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2})0*)?$/D', $amount, $parts));
        self::check((bool) preg_match('/[1-9]/', $amount));

        return $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    public function create(string $reference, string $amount, string $ip): array
    {
        self::check((bool) filter_var($ip, FILTER_VALIDATE_IP));
        $result = $this->request('/mapi.php', [
            'out_trade_no' => $reference,
            'type' => $this->asset,
            'money' => self::amount($amount),
            'name' => 'Commerce order',
            'clientip' => $ip,
            'notify_url' => $this->notify,
            'return_url' => $this->back,
        ]);
        self::check(($result['checkout_check'] ?? null) === true && self::validId($result['trade_no'] ?? null));
        self::check((bool) preg_match('~^'.preg_quote($this->origin, '~').'/pay/[0-9a-f]{32}$~D', $result['payurl'] ?? ''));

        return $result;
    }

    public function notification(string $query): array
    {
        self::check($this->network === 'bsc');
        return $this->verify($query, false);
    }

    public function checkout(string $body): array
    {
        return $this->verify($body, true);
    }

    private function verify(string $query, bool $checkout): array
    {
        self::check(strlen($query) <= 8192);
        $fields = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            self::check(count($parts) === 2 && ! isset($fields[$parts[0]]));
            $fields[$parts[0]] = urldecode($parts[1]);
        }
        self::check(count($fields) === ($checkout ? 8 : 9)
            && ($fields['sign_type'] ?? null) === 'MD5'
            && ($fields['pid'] ?? null) === $this->pid
            && ($fields['type'] ?? null) === $this->asset
            && ($checkout || ($fields['name'] ?? null) === 'Commerce order')
            && ($fields['trade_status'] ?? null) === ($checkout ? 'CHECKOUT' : 'TRADE_SUCCESS')
            && self::validId($fields['trade_no'] ?? null)
            && self::validId($fields['out_trade_no'] ?? null)
            && isset($fields['money'], $fields['sign'])
            && self::amount($fields['money']) === $fields['money']
            && hash_equals($this->signature($fields), $fields['sign']));

        return $fields;
    }

    public function query(string $reference, string $trade, string $amount): array
    {
        $result = $this->request('/api.php', [
            'act' => 'order',
            'out_trade_no' => $reference,
            'trade_no' => $trade,
        ]);
        self::check(($result['out_trade_no'] ?? null) === $reference
            && ($result['trade_no'] ?? null) === $trade
            && ($result['pid'] ?? null) === (int) $this->pid
            && ($result['name'] ?? null) === 'Commerce order'
            && ($result['network'] ?? null) === $this->network
            && ($result['type'] ?? null) === $this->asset
            && ($result['currency'] ?? null) === strtoupper($this->asset)
            && ($result['money'] ?? null) === $amount);

        return $result;
    }

    public function confirm(string $reference, string $trade, string $amount): void
    {
        self::check($this->network === 'bsc');
        $result = $this->query($reference, $trade, $amount);
        self::check(($result['status'] ?? null) === 1 && ($result['collect_status'] ?? null) === 'paid');
    }

    public static function check(bool $condition): void
    {
        if (! $condition) {
            throw new UnexpectedValueException('Collect validation failed.');
        }
    }

    private function request(string $path, array $fields): array
    {
        $fields['pid'] = $this->pid;
        $fields['sign_type'] = 'MD5';
        $fields['sign'] = $this->signature($fields);
        $result = ($this->post)($this->origin.$path, $fields);
        self::check(($result['code'] ?? null) === 1);

        return $result;
    }

    private function signature(array $fields): string
    {
        unset($fields['sign'], $fields['sign_type']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $value) {
            if ($value !== '') {
                $pairs[] = $key.'='.$value;
            }
        }

        return md5(implode('&', $pairs).$this->key);
    }

    private static function validId(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[a-f0-9]{32}$/D', $value);
    }
}
