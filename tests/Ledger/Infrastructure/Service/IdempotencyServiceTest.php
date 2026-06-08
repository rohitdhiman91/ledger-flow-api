<?php

declare(strict_types=1);

namespace App\Tests\Ledger\Infrastructure\Service;

use App\Ledger\Application\Exception\DuplicateTransactionException;
use App\Ledger\Infrastructure\Service\IdempotencyService;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;

final class IdempotencyServiceTest extends TestCase
{
    public function testAcquireSucceedsWhenKeyIsAvailable(): void
    {
        $redis = $this->createMock(ClientInterface::class);
        $redis
            ->expects(self::once())
            ->method('__call')
            ->with(
                'set',
                self::callback(static function (array $args): bool {
                    return $args[0] === 'idempotency:transfer:fresh-key'
                        && $args[1] === '1'
                        && $args[2] === 'EX'
                        && $args[3] === 86400
                        && $args[4] === 'NX';
                }),
            )
            ->willReturn('OK');

        $service = new IdempotencyService($redis);

        $service->acquire('fresh-key');

        // The mock-expectation above counts as the assertion; this self-check
        // keeps PHPUnit from warning about a risky test.
        self::assertTrue(true);
    }

    public function testAcquireThrowsDuplicateTransactionExceptionOnCollision(): void
    {
        $redis = $this->createMock(ClientInterface::class);
        $redis
            ->expects(self::once())
            ->method('__call')
            ->with('set', self::isType('array'))
            ->willReturn(null);

        $service = new IdempotencyService($redis);

        $this->expectException(DuplicateTransactionException::class);
        $this->expectExceptionMessage('Duplicate transaction for idempotency key "dup-key".');

        $service->acquire('dup-key');
    }
}
