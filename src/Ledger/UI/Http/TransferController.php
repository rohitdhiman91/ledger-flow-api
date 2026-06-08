<?php

declare(strict_types=1);

namespace App\Ledger\UI\Http;

use App\Ledger\Application\Service\TransferService;
use App\Ledger\Domain\ValueObject\Money;
use App\Ledger\Infrastructure\Service\IdempotencyService;
use App\Ledger\UI\Http\Dto\TransferRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class TransferController
{
    private const IDEMPOTENCY_KEY_HEADER = 'Idempotency-Key';
    private const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9_\-:.]{1,64}$/';

    public function __construct(
        private readonly TransferService $transferService,
        private readonly IdempotencyService $idempotencyService,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/api/transfers', name: 'api_transfer_create', methods: ['POST'])]
    public function __invoke(
        Request $request,
        #[MapRequestPayload] TransferRequest $payload,
    ): JsonResponse {
        $idempotencyKey = $this->requireIdempotencyKey($request);

        $this->idempotencyService->acquire($idempotencyKey);

        $this->logger->info('Transfer requested', [
            'idempotency_key' => $idempotencyKey,
            'from_account_id' => $payload->fromAccountId,
            'to_account_id' => $payload->toAccountId,
            'amount' => $payload->amount,
            'currency' => $payload->currency,
        ]);

        $transaction = $this->transferService->transfer(
            Uuid::fromString($payload->fromAccountId),
            Uuid::fromString($payload->toAccountId),
            new Money($payload->amount, $payload->currency),
            $idempotencyKey,
        );

        $this->logger->info('Transfer posted', [
            'idempotency_key' => $idempotencyKey,
            'transaction_id' => $transaction->id()->toRfc4122(),
        ]);

        return new JsonResponse(
            [
                'transactionId' => $transaction->id()->toRfc4122(),
                'reference' => $transaction->reference(),
                'type' => $transaction->type()->value,
                'status' => $transaction->status()->value,
                'postedAt' => $transaction->postedAt()?->format(\DateTimeInterface::ATOM),
            ],
            Response::HTTP_CREATED,
        );
    }

    private function requireIdempotencyKey(Request $request): string
    {
        $key = $request->headers->get(self::IDEMPOTENCY_KEY_HEADER);

        if ($key === null || trim($key) === '') {
            throw new BadRequestHttpException(
                sprintf('%s header is required.', self::IDEMPOTENCY_KEY_HEADER),
            );
        }

        if (preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) !== 1) {
            throw new BadRequestHttpException(
                sprintf('%s must match %s.', self::IDEMPOTENCY_KEY_HEADER, self::IDEMPOTENCY_KEY_PATTERN),
            );
        }

        return $key;
    }
}
