<?php

declare(strict_types=1);

namespace App\Ledger\Domain\Account;

use App\Ledger\Domain\ValueObject\Exception\CurrencyMismatchException;
use App\Ledger\Domain\ValueObject\Money;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'accounts')]
#[ORM\UniqueConstraint(name: 'uniq_accounts_account_number', columns: ['account_number'])]
#[ORM\Index(name: 'idx_accounts_status', columns: ['status'])]
// Not `final`: Doctrine ORM subclasses every managed entity for its proxy
// objects — a documented framework requirement. Value objects and services
// elsewhere in the project remain `final` per convention.
class Account
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'account_number', type: Types::STRING, length: 32)]
    private string $accountNumber;

    #[ORM\Column(name: 'holder_name', type: Types::STRING, length: 160)]
    private string $holderName;

    #[ORM\Column(type: Types::STRING, length: 3, options: ['fixed' => true])]
    private string $currency;

    #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 4)]
    private string $balance;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: AccountStatus::class)]
    private AccountStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Uuid $id,
        string $accountNumber,
        string $holderName,
        string $currency,
        string $balance,
        AccountStatus $status,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ) {
        $this->id = $id;
        $this->accountNumber = $accountNumber;
        $this->holderName = $holderName;
        $this->currency = $currency;
        $this->balance = $balance;
        $this->status = $status;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function accountNumber(): string
    {
        return $this->accountNumber;
    }

    public function holderName(): string
    {
        return $this->holderName;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function balance(): string
    {
        return $this->balance;
    }

    public function status(): AccountStatus
    {
        return $this->status;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function balanceAsMoney(): Money
    {
        return new Money($this->balance, $this->currency);
    }

    public function updateBalance(Money $newBalance): void
    {
        if ($newBalance->currency !== $this->currency) {
            throw CurrencyMismatchException::between($this->currency, $newBalance->currency);
        }

        $this->balance = $newBalance->amount;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
