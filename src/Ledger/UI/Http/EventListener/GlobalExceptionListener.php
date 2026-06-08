<?php

declare(strict_types=1);

namespace App\Ledger\UI\Http\EventListener;

use App\Ledger\Application\Exception\DuplicateTransactionException;
use App\Ledger\Domain\Account\Exception\AccountNotFoundException;
use App\Ledger\Domain\Account\Exception\InsufficientFundsException;
use App\Ledger\Domain\ValueObject\Exception\CurrencyMismatchException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsEventListener(event: ExceptionEvent::class)]
final class GlobalExceptionListener
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$this->shouldHandle($event)) {
            return;
        }

        $throwable = $event->getThrowable();

        $validation = $this->extractValidation($throwable);
        if ($validation !== null) {
            $this->logger->info('Request rejected: validation failed', [
                'violations' => $this->violationsOf($validation),
            ]);

            $event->setResponse(new JsonResponse(
                [
                    'code' => 'validation_failed',
                    'message' => 'The request payload is invalid.',
                    'violations' => $this->violationsOf($validation),
                ],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ));

            return;
        }

        [$status, $code] = $this->resolve($throwable);

        if ($status >= 500) {
            $this->logger->error('Unhandled exception', [
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);
        } else {
            $this->logger->info('Request rejected', [
                'code' => $code,
                'status' => $status,
                'message' => $throwable->getMessage(),
            ]);
        }

        $event->setResponse(new JsonResponse(
            [
                'code' => $code,
                'message' => $this->safeMessageFor($throwable, $status),
            ],
            $status,
        ));
    }

    private function shouldHandle(ExceptionEvent $event): bool
    {
        $path = $event->getRequest()->getPathInfo();

        return str_starts_with($path, '/api/');
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function resolve(\Throwable $t): array
    {
        return match (true) {
            $t instanceof DuplicateTransactionException => [Response::HTTP_CONFLICT, 'duplicate_transaction'],
            $t instanceof InsufficientFundsException => [Response::HTTP_BAD_REQUEST, 'insufficient_funds'],
            $t instanceof CurrencyMismatchException => [Response::HTTP_BAD_REQUEST, 'currency_mismatch'],
            $t instanceof AccountNotFoundException => [Response::HTTP_NOT_FOUND, 'account_not_found'],
            $t instanceof HttpExceptionInterface => [$t->getStatusCode(), 'http_error'],
            default => [Response::HTTP_INTERNAL_SERVER_ERROR, 'internal_error'],
        };
    }

    private function extractValidation(\Throwable $t): ?ValidationFailedException
    {
        if ($t instanceof ValidationFailedException) {
            return $t;
        }

        $previous = $t->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            return $previous;
        }

        return null;
    }

    /**
     * @return list<array{field: string, message: string}>
     */
    private function violationsOf(ValidationFailedException $e): array
    {
        $out = [];
        /** @var ConstraintViolationInterface $violation */
        foreach ($e->getViolations() as $violation) {
            $out[] = [
                'field' => $violation->getPropertyPath(),
                'message' => (string) $violation->getMessage(),
            ];
        }

        return $out;
    }

    private function safeMessageFor(\Throwable $t, int $status): string
    {
        if ($status >= 500) {
            return 'Internal server error.';
        }

        return $t->getMessage();
    }
}
