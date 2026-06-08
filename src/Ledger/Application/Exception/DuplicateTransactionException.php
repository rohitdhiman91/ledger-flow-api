<?php

declare(strict_types=1);

namespace App\Ledger\Application\Exception;

use App\Ledger\Domain\LedgerDomainException;

final class DuplicateTransactionException extends LedgerDomainException
{
    public static function forKey(string $idempotencyKey): self
    {
        return new self(sprintf('Duplicate transaction for idempotency key "%s".', $idempotencyKey));
    }
}
