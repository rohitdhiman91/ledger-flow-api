<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Account\Exception;

use App\Ledger\Domain\LedgerDomainException;
use Symfony\Component\Uid\Uuid;

final class AccountNotFoundException extends LedgerDomainException
{
    public static function forId(Uuid $id): self
    {
        return new self(sprintf('Account "%s" not found.', $id->toRfc4122()));
    }
}
