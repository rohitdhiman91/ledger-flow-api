<?php

declare(strict_types=1);

namespace App\Ledger\Domain\ValueObject;

use App\Ledger\Domain\ValueObject\Exception\CurrencyMismatchException;

final readonly class Money
{
    private const SCALE = 4;
    private const AMOUNT_REGEX = '/^-?(0|[1-9]\d*)(\.\d+)?$/';
    private const CURRENCY_REGEX = '/^[A-Z]{3}$/';

    public string $amount;
    public string $currency;

    public function __construct(string $amount, string $currency)
    {
        if (preg_match(self::AMOUNT_REGEX, $amount) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('Money amount "%s" is not a valid decimal number.', $amount),
            );
        }

        $normalizedCurrency = strtoupper($currency);
        if (preg_match(self::CURRENCY_REGEX, $normalizedCurrency) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('Currency "%s" is not a valid ISO 4217 alpha-3 code.', $currency),
            );
        }

        $this->amount = bcadd($amount, '0', self::SCALE);
        $this->currency = $normalizedCurrency;
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(bcadd($this->amount, $other->amount, self::SCALE), $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(bcsub($this->amount, $other->amount, self::SCALE), $this->currency);
    }

    public function isGreaterThanOrEqual(self $other): bool
    {
        $this->assertSameCurrency($other);

        return bccomp($this->amount, $other->amount, self::SCALE) >= 0;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw CurrencyMismatchException::between($this->currency, $other->currency);
        }
    }
}
