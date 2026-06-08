<?php

declare(strict_types=1);

namespace App\Ledger\Infrastructure\Service;

use App\Ledger\Application\Exception\DuplicateTransactionException;
use Predis\ClientInterface;

final class IdempotencyService
{
    private const KEY_PREFIX = 'idempotency:transfer:';
    private const TTL_SECONDS = 86400;

    public function __construct(
        private readonly ClientInterface $redis,
    ) {
    }

    /**
     * Atomically reserves the idempotency key via `SET key 1 EX 86400 NX`.
     *
     * The reservation is NOT released on downstream failure: a retry with the
     * same key intentionally returns the same duplicate verdict. To re-issue a
     * logically-different operation the caller must use a fresh key.
     *
     * @throws DuplicateTransactionException If the key has already been used.
     */
    public function acquire(string $idempotencyKey): void
    {
        $cacheKey = self::KEY_PREFIX . $idempotencyKey;

        $result = $this->redis->set($cacheKey, '1', 'EX', self::TTL_SECONDS, 'NX');

        if ($result === null) {
            throw DuplicateTransactionException::forKey($idempotencyKey);
        }
    }
}
