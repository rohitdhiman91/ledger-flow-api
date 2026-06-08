<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Account\Exception;

use App\Ledger\Domain\LedgerDomainException;
use App\Ledger\Domain\ValueObject\Money;
use Symfony\Component\Uid\Uuid;

final class InsufficientFundsException extends LedgerDomainException
{
    public static function forAccount(Uuid $accountId, Money $available, Money $required): self
    {
        return new self(sprintf(
            'Account "%s" has insufficient funds: available %s %s, required %s %s.',
            $accountId->toRfc4122(),
            $available->amount,
            $available->currency,
            $required->amount,
            $required->currency,
        ));
    }
}
