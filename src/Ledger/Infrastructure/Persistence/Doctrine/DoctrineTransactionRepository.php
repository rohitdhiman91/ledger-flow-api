<?php

declare(strict_types=1);

namespace App\Ledger\Infrastructure\Persistence\Doctrine;

use App\Ledger\Domain\Transaction\Transaction;
use App\Ledger\Domain\Transaction\TransactionRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineTransactionRepository implements TransactionRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Transaction $transaction): void
    {
        $this->entityManager->persist($transaction);
    }
}
