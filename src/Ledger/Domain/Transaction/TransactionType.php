<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Transaction;

enum TransactionType: string
{
    case Transfer = 'transfer';
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case Fee = 'fee';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';
}
