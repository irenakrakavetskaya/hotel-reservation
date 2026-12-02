<?php

declare(strict_types=1);

namespace App\Domain\System\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Psr\Log\LoggerInterface;

final class ReadinessProbe
{
    public function __construct(
        private readonly Connection $connection,
        private readonly \Redis $redis,
        private readonly LoggerInterface $logger,
    ) {}

    public function isReady(): bool
    {
        try {
            $this->connection->fetchOne('SELECT 1');
        } catch (Exception $exception) {
            $this->logger->error('Readiness database check failed.');

            return false;
        }

        try {
            if (false === $this->redis->ping()) {
                $this->logger->error('Readiness Redis check failed.');

                return false;
            }
        } catch (\RedisException $exception) {
            $this->logger->error('Readiness Redis check failed.');

            return false;
        }

        return true;
    }
}
