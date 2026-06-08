<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260607083210 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ledger schema: accounts + double-entry ledger_transactions / ledger_entries.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE accounts (id BINARY(16) NOT NULL, account_number VARCHAR(32) NOT NULL, holder_name VARCHAR(160) NOT NULL, currency CHAR(3) NOT NULL, balance NUMERIC(20, 4) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_accounts_status (status), UNIQUE INDEX uniq_accounts_account_number (account_number), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE ledger_entries (id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL, direction VARCHAR(6) NOT NULL, amount NUMERIC(20, 4) NOT NULL, currency CHAR(3) NOT NULL, balance_after NUMERIC(20, 4) NOT NULL, created_at DATETIME NOT NULL, transaction_id BINARY(16) NOT NULL, INDEX idx_ledger_entries_account_created (account_id, created_at), INDEX idx_ledger_entries_transaction (transaction_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE ledger_transactions (id BINARY(16) NOT NULL, reference VARCHAR(64) NOT NULL, type VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, description VARCHAR(255) DEFAULT NULL, occurred_at DATETIME NOT NULL, posted_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_ledger_transactions_status (status), INDEX idx_ledger_transactions_occurred_at (occurred_at), UNIQUE INDEX uniq_ledger_transactions_reference (reference), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ledger_entries ADD CONSTRAINT fk_ledger_entries_transaction FOREIGN KEY (transaction_id) REFERENCES ledger_transactions (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ledger_entries DROP FOREIGN KEY fk_ledger_entries_transaction');
        $this->addSql('DROP TABLE ledger_entries');
        $this->addSql('DROP TABLE ledger_transactions');
        $this->addSql('DROP TABLE accounts');
    }
}
