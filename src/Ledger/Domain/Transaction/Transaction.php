<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Transaction;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'ledger_transactions')]
#[ORM\UniqueConstraint(name: 'uniq_ledger_transactions_reference', columns: ['reference'])]
#[ORM\Index(name: 'idx_ledger_transactions_status', columns: ['status'])]
#[ORM\Index(name: 'idx_ledger_transactions_occurred_at', columns: ['occurred_at'])]
// Not `final`: Doctrine subclasses entities for proxies. See Account.php.
class Transaction
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $reference;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: TransactionType::class)]
    private TransactionType $type;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: TransactionStatus::class)]
    private TransactionStatus $status;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $description;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(name: 'posted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $postedAt;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Entry> */
    #[ORM\OneToMany(
        mappedBy: 'transaction',
        targetEntity: Entry::class,
        cascade: ['persist'],
        orphanRemoval: false,
    )]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $entries;

    public function __construct(
        Uuid $id,
        string $reference,
        TransactionType $type,
        TransactionStatus $status,
        ?string $description,
        \DateTimeImmutable $occurredAt,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $postedAt = null,
    ) {
        $this->id = $id;
        $this->reference = $reference;
        $this->type = $type;
        $this->status = $status;
        $this->description = $description;
        $this->occurredAt = $occurredAt;
        $this->createdAt = $createdAt;
        $this->postedAt = $postedAt;
        $this->entries = new ArrayCollection();
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function type(): TransactionType
    {
        return $this->type;
    }

    public function status(): TransactionStatus
    {
        return $this->status;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function postedAt(): ?\DateTimeImmutable
    {
        return $this->postedAt;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Collection<int, Entry> */
    public function entries(): Collection
    {
        return $this->entries;
    }

    public function addEntry(Entry $entry): void
    {
        if ($this->entries->contains($entry)) {
            return;
        }

        $this->entries->add($entry);
    }
}
