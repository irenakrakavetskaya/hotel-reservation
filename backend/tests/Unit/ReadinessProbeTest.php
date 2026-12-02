<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\System\Service\ReadinessProbe;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReadinessProbeTest extends TestCase
{
    public function testHealthyDependenciesAreReadOnly(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')->with('SELECT 1')->willReturn(1);
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::once())->method('ping')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertTrue((new ReadinessProbe($connection, $redis, $logger))->isReady());
    }

    public function testDatabaseFailureIsUnavailable(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willThrowException(new InvalidArgumentException('database unavailable'));
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::never())->method('ping');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Readiness database check failed.');

        self::assertFalse((new ReadinessProbe($connection, $redis, $logger))->isReady());
    }

    public function testRedisFailureIsUnavailable(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $redis = $this->createStub(\Redis::class);
        $redis->method('ping')->willThrowException(new \RedisException('redis unavailable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Readiness Redis check failed.');

        self::assertFalse((new ReadinessProbe($connection, $redis, $logger))->isReady());
    }
}
