<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Transaction;

enum Direction: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
