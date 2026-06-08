<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Transaction;

interface TransactionRepositoryInterface
{
    public function save(Transaction $transaction): void;
}
