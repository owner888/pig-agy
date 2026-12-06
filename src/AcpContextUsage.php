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

    /** The footer's own shape for context, e.g. `1.3%/1.0M` — the same reading a model gives. */
    public function line(): string
    {
        $line = number_format($this->used / $this->size * 100, 1) . '%/' . \Pig\CodingAgent\Interactive\FooterComponent::tokens($this->size);
        if ($this->amount !== null && $this->currency !== null) {
            $line .= ' · ' . json_encode($this->amount, JSON_THROW_ON_ERROR) . ' ' . $this->currency;
        }
        return $line;
    }

    /** The same reading named, for `/agy usage` where nothing around it says what it is. */
    public function label(): string
    {
        return 'ACP context: ' . number_format($this->used) . '/' . number_format($this->size) . ' (' . number_format($this->used / $this->size * 100, 1) . '%)';
    }

    /** How much of the reported context window is used, 0..1. */
    public function ratio(): float
    {
        return $this->used / $this->size;
    }

    public function toArray(): array
    {
        return ['used' => $this->used, 'size' => $this->size, ...($this->amount === null ? [] : ['cost' => ['amount' => $this->amount, 'currency' => $this->currency]])];
    }
}
