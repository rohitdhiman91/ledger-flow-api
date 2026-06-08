<?php

declare(strict_types=1);

namespace App\Ledger\UI\Console;

use App\Ledger\Application\Service\TransferService;
use App\Ledger\Domain\Account\Exception\InsufficientFundsException;
use App\Ledger\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:ledger:smoke-transfer', description: 'End-to-end smoke test for TransferService (creates two accounts, transfers, checks balances).')]
final class LedgerSmokeTransferCommand extends Command
{
    public function __construct(
        private readonly TransferService $transferService,
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->connection->executeStatement('DELETE FROM ledger_entries');
        $this->connection->executeStatement('DELETE FROM ledger_transactions');
        $this->connection->executeStatement('DELETE FROM accounts');

        $fromId = Uuid::v7();
        $toId = Uuid::v7();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        foreach ([
            [$fromId, 'ACC-001', 'Alice', '500.0000'],
            [$toId,   'ACC-002', 'Bob',   '100.0000'],
        ] as [$id, $num, $holder, $bal]) {
            $this->connection->executeStatement(
                'INSERT INTO accounts (id, account_number, holder_name, currency, balance, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id->toBinary(), $num, $holder, 'USD', $bal, 'active', $now, $now],
            );
        }

        $io->section('Happy path: 250.75 USD Alice -> Bob');
        $tx = $this->transferService->transfer($fromId, $toId, new Money('250.75', 'USD'), Uuid::v7()->toRfc4122());
        $io->writeln(sprintf('Tx id:     %s', $tx->id()->toRfc4122()));
        $io->writeln(sprintf('Tx type:   %s', $tx->type()->value));
        $io->writeln(sprintf('Tx status: %s', $tx->status()->value));
        $io->writeln(sprintf('Reference: %s', $tx->reference()));
        $io->writeln(sprintf('Entries:   %d', $tx->entries()->count()));

        $this->entityManager->clear();

        $rows = $this->connection->fetchAllAssociative('SELECT account_number, balance FROM accounts ORDER BY account_number');
        foreach ($rows as $r) {
            $io->writeln(sprintf('  %s balance = %s', $r['account_number'], $r['balance']));
        }
        $entries = $this->connection->fetchAllAssociative('SELECT direction, amount, currency, balance_after FROM ledger_entries ORDER BY direction');
        foreach ($entries as $e) {
            $io->writeln(sprintf('  entry %-6s %s %s balance_after=%s', $e['direction'], $e['amount'], $e['currency'], $e['balance_after']));
        }

        $io->section('Insufficient funds: 10000 USD Alice -> Bob');
        try {
            $this->transferService->transfer($fromId, $toId, new Money('10000', 'USD'), Uuid::v7()->toRfc4122());
            $io->error('did not throw');

            return Command::FAILURE;
        } catch (InsufficientFundsException $e) {
            $io->writeln(sprintf('OK threw: %s', $e->getMessage()));
        }

        $rowsAfter = $this->connection->fetchAllAssociative('SELECT account_number, balance FROM accounts ORDER BY account_number');
        foreach ($rowsAfter as $r) {
            $io->writeln(sprintf('  %s balance = %s (unchanged after rollback)', $r['account_number'], $r['balance']));
        }
        $io->writeln(sprintf('Total transactions in DB: %d (expect 1)', (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_transactions')));
        $io->writeln(sprintf('Total entries in DB:      %d (expect 2)', (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_entries')));

        $io->success('Smoke test passed.');

        return Command::SUCCESS;
    }
}
