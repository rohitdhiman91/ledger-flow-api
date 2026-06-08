<?php

declare(strict_types=1);

namespace App\Ledger\UI\Http\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class TransferRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $fromAccountId,

        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $toAccountId,

        #[Assert\NotBlank]
        #[Assert\Regex(
            pattern: '/^(0|[1-9]\d*)(\.\d{1,4})?$/',
            message: 'Amount must be a non-negative decimal with up to 4 fractional digits.',
        )]
        #[Assert\Positive(message: 'Amount must be greater than zero.')]
        public string $amount,

        #[Assert\NotBlank]
        #[Assert\Currency]
        public string $currency,
    ) {
    }
}
