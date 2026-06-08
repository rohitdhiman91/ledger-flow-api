<?php

declare(strict_types=1);

namespace App\Ledger\Domain\ValueObject\Exception;

use App\Ledger\Domain\LedgerDomainException;

final class CurrencyMismatchException extends LedgerDomainException
{
    public static function between(string $left, string $right): self
    {
        return new self(sprintf('Currency mismatch: "%s" vs "%s".', $left, $right));
    }
}
