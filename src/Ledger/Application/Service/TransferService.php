<?php

declare(strict_types=1);

namespace App\Ledger\Application\Service;

use App\Ledger\Domain\Account\Account;
use App\Ledger\Domain\Account\Exception\InsufficientFundsException;
use App\Ledger\Domain\Transaction\Direction;
use App\Ledger\Domain\Transaction\Entry;
use App\Ledger\Domain\Transaction\Transaction;
use App\Ledger\Domain\Transaction\TransactionRepositoryInterface;
use App\Ledger\Domain\Transaction\TransactionStatus;
use App\Ledger\Domain\Transaction\TransactionType;
use App\Ledger\Domain\ValueObject\Money;
use App\Ledger\Infrastructure\Service\LockingService;
use Symfony\Component\Uid\Uuid;

final readonly class TransferService
{
    public function __construct(
        private LockingService $lockingService,
        private TransactionRepositoryInterface $transactionRepository,
    ) {
    }

    /**
     * Orchestrates a transfer of `$amount` between two accounts.
     *
     * Both accounts are pessimistically locked in a deterministic order via the
     * LockingService; the whole flow runs inside the locking transaction so
     * either every change is committed or none is.
     *
     * @throws InsufficientFundsException If the source account cannot cover the amount.
     */
    public function transfer(
        Uuid $fromAccountId,
        Uuid $toAccountId,
        Money $amount,
        string $idempotencyKey,
    ): Transaction {
        return $this->lockingService->withLockedAccounts(
            $fromAccountId,
            $toAccountId,
            function (Account $from, Account $to) use ($amount, $idempotencyKey): Transaction {
                $availableBalance = $from->balanceAsMoney();

                if (!$availableBalance->isGreaterThanOrEqual($amount)) {
                    throw InsufficientFundsException::forAccount(
                        $from->id(),
                        $availableBalance,
                        $amount,
                    );
                }

                $newFromBalance = $availableBalance->subtract($amount);
                $newToBalance = $to->balanceAsMoney()->add($amount);

                $now = new \DateTimeImmutable();

                $transaction = new Transaction(
                    id: Uuid::v7(),
                    reference: $idempotencyKey,
                    type: TransactionType::Transfer,
                    status: TransactionStatus::Posted,
                    description: null,
                    occurredAt: $now,
                    createdAt: $now,
                    postedAt: $now,
                );

                $debit = new Entry(
                    id: Uuid::v7(),
                    transaction: $transaction,
                    accountId: $from->id(),
                    direction: Direction::Debit,
                    amount: $amount->amount,
                    currency: $amount->currency,
                    balanceAfter: $newFromBalance->amount,
                    createdAt: $now,
                );

                $credit = new Entry(
                    id: Uuid::v7(),
                    transaction: $transaction,
                    accountId: $to->id(),
                    direction: Direction::Credit,
                    amount: $amount->amount,
                    currency: $amount->currency,
                    balanceAfter: $newToBalance->amount,
                    createdAt: $now,
                );

                $transaction->addEntry($debit);
                $transaction->addEntry($credit);

                $from->updateBalance($newFromBalance);
                $to->updateBalance($newToBalance);

                $this->transactionRepository->save($transaction);

                return $transaction;
            },
        );
    }
}
