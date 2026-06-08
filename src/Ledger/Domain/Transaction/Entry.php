<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Transaction;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'ledger_entries')]
#[ORM\Index(name: 'idx_ledger_entries_account_created', columns: ['account_id', 'created_at'])]
#[ORM\Index(name: 'idx_ledger_entries_transaction', columns: ['transaction_id'])]
// Not `final`: Doctrine subclasses entities for proxies. See Account.php.
class Entry
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Transaction::class, inversedBy: 'entries')]
    #[ORM\JoinColumn(name: 'transaction_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Transaction $transaction;

    #[ORM\Column(name: 'account_id', type: 'uuid')]
    private Uuid $accountId;

    #[ORM\Column(type: Types::STRING, length: 6, enumType: Direction::class)]
    private Direction $direction;

    #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 4)]
    private string $amount;

    #[ORM\Column(type: Types::STRING, length: 3, options: ['fixed' => true])]
    private string $currency;

    #[ORM\Column(name: 'balance_after', type: Types::DECIMAL, precision: 20, scale: 4)]
    private string $balanceAfter;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Uuid $id,
        Transaction $transaction,
        Uuid $accountId,
        Direction $direction,
        string $amount,
        string $currency,
        string $balanceAfter,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->transaction = $transaction;
        $this->accountId = $accountId;
        $this->direction = $direction;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->balanceAfter = $balanceAfter;
        $this->createdAt = $createdAt;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function transaction(): Transaction
    {
        return $this->transaction;
    }

    public function accountId(): Uuid
    {
        return $this->accountId;
    }

    public function direction(): Direction
    {
        return $this->direction;
    }

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function balanceAfter(): string
    {
        return $this->balanceAfter;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
