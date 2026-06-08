<?php

declare(strict_types=1);

namespace App\Tests\Ledger\Domain\ValueObject;

use App\Ledger\Domain\ValueObject\Exception\CurrencyMismatchException;
use App\Ledger\Domain\ValueObject\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAddThrowsCurrencyMismatchException(): void
    {
        $usd = new Money('10', 'USD');
        $eur = new Money('5', 'EUR');

        $this->expectException(CurrencyMismatchException::class);
        $this->expectExceptionMessage('Currency mismatch: "USD" vs "EUR".');

        $usd->add($eur);
    }

    public function testSubtractThrowsCurrencyMismatchException(): void
    {
        $usd = new Money('10', 'USD');
        $gbp = new Money('5', 'GBP');

        $this->expectException(CurrencyMismatchException::class);
        $this->expectExceptionMessage('Currency mismatch: "USD" vs "GBP".');

        $usd->subtract($gbp);
    }

    public function testIsGreaterThanOrEqualThrowsCurrencyMismatchException(): void
    {
        $usd = new Money('10', 'USD');
        $jpy = new Money('10', 'JPY');

        $this->expectException(CurrencyMismatchException::class);
        $this->expectExceptionMessage('Currency mismatch: "USD" vs "JPY".');

        $usd->isGreaterThanOrEqual($jpy);
    }

    public function testConstructorRejectsNonNumericAmount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Money amount "abc" is not a valid decimal number.');

        new Money('abc', 'USD');
    }

    public function testConstructorRejectsInvalidCurrency(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Currency "XX" is not a valid ISO 4217 alpha-3 code.');

        new Money('10', 'XX');
    }
}
