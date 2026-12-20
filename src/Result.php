<?php

declare(strict_types=1);

namespace Stapleport\Collect;

use craft\commerce\base\RequestResponseInterface;
use yii\base\NotSupportedException;

final readonly class Result implements RequestResponseInterface
{
    public function __construct(
        private string $code,
        private string $message,
        private string $trade = '',
        private string $url = '',
    ) {}

    public function isSuccessful(): bool { return $this->code === 'paid'; }
    public function isProcessing(): bool { return false; }
    public function isRedirect(): bool { return $this->url !== ''; }
    public function getRedirectMethod(): string { return 'GET'; }
    public function getRedirectData(): array { return []; }
    public function getRedirectUrl(): string { return $this->url; }
    public function getTransactionReference(): string { return $this->trade; }
    public function getCode(): string { return $this->code; }
    public function getData(): array { return ['trade' => $this->trade, 'code' => $this->code]; }
    public function getMessage(): string { return $this->message; }
    public function redirect(): void { throw new NotSupportedException(); }
}
