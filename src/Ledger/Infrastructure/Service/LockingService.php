<?php

declare(strict_types=1);

namespace App\Ledger\Infrastructure\Service;

use App\Ledger\Domain\Account\Account;
use App\Ledger\Domain\Account\Exception\AccountNotFoundException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class LockingService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Acquires PESSIMISTIC_WRITE locks on the two specified accounts in a
     * deterministic order (sorted by id) inside a Doctrine transaction.
     *
     * Sorting before locking prevents the classic AB/BA deadlock when two
     * concurrent transfers move funds in opposite directions between the same
     * pair of accounts.
     *
     * The callback receives the two locked accounts in the SAME order as the
     * arguments — the internal sort is invisible to callers. The whole block
     * runs inside `wrapInTransaction`, which flushes and commits on success
     * and rolls back on any thrown exception.
     *
     * @template TReturn
     * @param  callable(Account, Account): TReturn $callback
     * @return TReturn
     *
     * @throws AccountNotFoundException If either account cannot be found.
     */
    public function withLockedAccounts(
        Uuid $firstAccountId,
        Uuid $secondAccountId,
        callable $callback,
    ): mixed {
        return $this->entityManager->wrapInTransaction(
            function () use ($firstAccountId, $secondAccountId, $callback): mixed {
                $firstIdString = $firstAccountId->toRfc4122();
                $secondIdString = $secondAccountId->toRfc4122();

                $uuidByString = [
                    $firstIdString => $firstAccountId,
                    $secondIdString => $secondAccountId,
                ];

                $ids = array_keys($uuidByString);
                sort($ids);

                $locked = [];
                foreach ($ids as $idString) {
                    $account = $this->entityManager->find(
                        Account::class,
                        $uuidByString[$idString],
                        LockMode::PESSIMISTIC_WRITE,
                    );

                    if (!$account instanceof Account) {
                        throw AccountNotFoundException::forId($uuidByString[$idString]);
                    }

                    $locked[$idString] = $account;
                }

                return $callback($locked[$firstIdString], $locked[$secondIdString]);
            },
        );
    }
}
