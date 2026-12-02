<?php

declare(strict_types=1);

namespace PigAgy;

/** ACP usage_update is context-window state and optional cumulative cost, not per-turn tokens. */
final readonly class AcpContextUsage
{
    private function __construct(public int $used, public int $size, public ?float $amount, public ?string $currency)
    {
    }

    public static function fromUpdate(array $update): ?self
    {
        $used = $update['used'] ?? null;
        $size = $update['size'] ?? null;
        if (!is_int($used) || $used < 0 || !is_int($size) || $size <= 0) {
            return null;
        }
        $amount = $update['cost']['amount'] ?? null;
        $currency = $update['cost']['currency'] ?? null;
        if ((!is_float($amount) && !is_int($amount)) || !is_finite((float) $amount) || $amount < 0
            || !is_string($currency) || preg_match('/\A[A-Za-z]{1,16}\z/', $currency) !== 1) {
            return new self($used, $size, null, null);
        }
        return new self($used, $size, (float) $amount, $currency);
    }

    public function line(): string
    {
        $line = 'ACP context: ' . number_format($this->used) . '/' . number_format($this->size) . ' (' . number_format($this->used / $this->size * 100, 1) . '%)';
        if ($this->amount !== null && $this->currency !== null) {
            $line .= ' · cumulative ' . json_encode($this->amount, JSON_THROW_ON_ERROR) . ' ' . $this->currency;
        }
        return $line;
    }

    public function toArray(): array
    {
        return ['used' => $this->used, 'size' => $this->size, ...($this->amount === null ? [] : ['cost' => ['amount' => $this->amount, 'currency' => $this->currency]])];
    }
}
