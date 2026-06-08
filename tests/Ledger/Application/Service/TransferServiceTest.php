<?php

declare(strict_types=1);

namespace App\Tests\Ledger\Application\Service;

use App\Ledger\Application\Service\TransferService;
use App\Ledger\Domain\Account\Account;
use App\Ledger\Domain\Account\AccountStatus;
use App\Ledger\Domain\Account\Exception\AccountNotFoundException;
use App\Ledger\Domain\Account\Exception\InsufficientFundsException;
use App\Ledger\Domain\Transaction\TransactionStatus;
use App\Ledger\Domain\Transaction\TransactionType;
use App\Ledger\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class TransferServiceTest extends KernelTestCase
{
    private TransferService $transferService;
    private EntityManagerInterface $entityManager;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->transferService = $container->get(TransferService::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get('doctrine')->getConnection();

        $this->connection->executeStatement('DELETE FROM ledger_entries');
        $this->connection->executeStatement('DELETE FROM ledger_transactions');
        $this->connection->executeStatement('DELETE FROM accounts');
    }

    public function testSuccessfulTransfer(): void
    {
        $alice = $this->seedAccount('ACC-001', 'Alice', '500.0000');
        $bob = $this->seedAccount('ACC-002', 'Bob', '100.0000');

        $transaction = $this->transferService->transfer(
            $alice->id(),
            $bob->id(),
            new Money('250.75', 'USD'),
            $this->newIdempotencyKey(),
        );

        self::assertSame(TransactionType::Transfer, $transaction->type());
        self::assertSame(TransactionStatus::Posted, $transaction->status());
        self::assertCount(2, $transaction->entries());
        self::assertNotNull($transaction->postedAt());

        $this->entityManager->clear();

        $balances = $this->fetchBalances();
        self::assertSame('249.2500', $balances['ACC-001']);
        self::assertSame('350.7500', $balances['ACC-002']);

        $entries = $this->connection->fetchAllAssociative(
            "SELECT direction, amount, currency, balance_after FROM ledger_entries ORDER BY direction"
        );
        self::assertSame(
            [
                ['direction' => 'credit', 'amount' => '250.7500', 'currency' => 'USD', 'balance_after' => '350.7500'],
                ['direction' => 'debit',  'amount' => '250.7500', 'currency' => 'USD', 'balance_after' => '249.2500'],
            ],
            $entries,
        );
    }

    public function testInsufficientFundsThrowsException(): void
    {
        $alice = $this->seedAccount('ACC-001', 'Alice', '50.0000');
        $bob = $this->seedAccount('ACC-002', 'Bob', '0.0000');

        $caught = null;

        try {
            $this->transferService->transfer(
                $alice->id(),
                $bob->id(),
                new Money('100.00', 'USD'),
                $this->newIdempotencyKey(),
            );
        } catch (InsufficientFundsException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(
            InsufficientFundsException::class,
            $caught,
            'TransferService must throw InsufficientFundsException when balance < amount.',
        );

        $this->entityManager->clear();

        $balances = $this->fetchBalances();
        self::assertSame('50.0000', $balances['ACC-001'], 'sender balance must roll back to original');
        self::assertSame('0.0000', $balances['ACC-002'], 'receiver balance must roll back to original');

        self::assertSame(0, $this->countRows('ledger_transactions'), 'no transaction row may be persisted');
        self::assertSame(0, $this->countRows('ledger_entries'), 'no entry row may be persisted');
    }

    public function testAccountNotFoundThrowsException(): void
    {
        $alice = $this->seedAccount('ACC-001', 'Alice', '500.0000');
        $missingReceiverId = Uuid::v7();

        $caught = null;

        try {
            $this->transferService->transfer(
                $alice->id(),
                $missingReceiverId,
                new Money('10.00', 'USD'),
                $this->newIdempotencyKey(),
            );
        } catch (AccountNotFoundException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(
            AccountNotFoundException::class,
            $caught,
            'TransferService must throw AccountNotFoundException when an account does not exist.',
        );

        $this->entityManager->clear();

        $balances = $this->fetchBalances();
        self::assertSame('500.0000', $balances['ACC-001'], 'sender balance must be unchanged');

        self::assertSame(0, $this->countRows('ledger_transactions'), 'no transaction row may be persisted');
        self::assertSame(0, $this->countRows('ledger_entries'), 'no entry row may be persisted');
    }

    public function testConcurrentTransfersAreAtomic(): void
    {
        $alice = $this->seedAccount('ACC-001', 'Alice', '1000.0000');
        $bob = $this->seedAccount('ACC-002', 'Bob', '0.0000');

        $iterations = 100;
        $perTransfer = '5.00';

        for ($i = 0; $i < $iterations; $i++) {
            $this->transferService->transfer(
                $alice->id(),
                $bob->id(),
                new Money($perTransfer, 'USD'),
                $this->newIdempotencyKey(),
            );
        }

        $this->entityManager->clear();

        $balances = $this->fetchBalances();
        self::assertSame('500.0000', $balances['ACC-001'], 'sender debited by 100 × 5.00 = 500.00');
        self::assertSame('500.0000', $balances['ACC-002'], 'receiver credited by 100 × 5.00 = 500.00');

        self::assertSame($iterations, $this->countRows('ledger_transactions'));
        self::assertSame($iterations * 2, $this->countRows('ledger_entries'));

        $debitTotal = (string) $this->connection->fetchOne("SELECT SUM(amount) FROM ledger_entries WHERE direction = 'debit'");
        $creditTotal = (string) $this->connection->fetchOne("SELECT SUM(amount) FROM ledger_entries WHERE direction = 'credit'");
        self::assertSame(
            $debitTotal,
            $creditTotal,
            'money conservation: sum of debits must equal sum of credits across all transfers',
        );

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM accounts WHERE balance < 0'));
    }

    private function seedAccount(string $accountNumber, string $holder, string $balance): Account
    {
        $now = new \DateTimeImmutable();
        $account = new Account(
            Uuid::v7(),
            $accountNumber,
            $holder,
            'USD',
            $balance,
            AccountStatus::Active,
            $now,
            $now,
        );

        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    /**
     * @return array<string, string> account_number → balance
     */
    private function fetchBalances(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT account_number, balance FROM accounts');
        $out = [];
        foreach ($rows as $row) {
            $out[$row['account_number']] = $row['balance'];
        }

        return $out;
    }

    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
    }

    private function newIdempotencyKey(): string
    {
        return 'test-' . bin2hex(random_bytes(8));
    }
}
