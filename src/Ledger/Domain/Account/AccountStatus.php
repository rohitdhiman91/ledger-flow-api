<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Account;

enum AccountStatus: string
{
    case Active = 'active';
    case Frozen = 'frozen';
    case Closed = 'closed';
}
