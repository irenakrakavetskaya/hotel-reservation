<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Service;

use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final class ExpiryCacheOutbox
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ReadCacheVersionService $versions,
        private readonly LoggerInterface $logger,
    ) {}

    public function flush(int $limit = 100): int
    {
        $failed = [];
        for ($attempt = 0; $attempt < $limit; ++$attempt) {
            $this->connection->beginTransaction();
            $row = false;
            try {
                $sql = 'SELECT id, hotel_id, room_type_id FROM reservation_expiry_cache_outbox';
                $parameters = [];
                $types = [];
                if ([] !== $failed) {
                    $sql .= ' WHERE id NOT IN (:failed)';
                    $parameters['failed'] = $failed;
                    $types['failed'] = ArrayParameterType::INTEGER;
                }
                $row = $this->connection->fetchAssociative($sql . ' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED', $parameters, $types);
                if (false === $row) {
                    $this->connection->commit();
                    break;
                }

                $this->versions->bump(CacheScopes::availabilityRead((int) $row['hotel_id'], (int) $row['room_type_id']));
                $this->connection->executeStatement('DELETE FROM reservation_expiry_cache_outbox WHERE id = :id', ['id' => $row['id']]);
                $this->connection->commit();
            } catch (\Throwable $e) {
                $this->connection->rollBack();
                if (false === $row) {
                    throw $e;
                }
                $failed[] = (int) $row['id'];
                $this->logger->error('Could not invalidate availability after reservation expiry.', ['outboxId' => $row['id'], 'exception' => $e]);
            }
        }

        return count($failed);
    }
}
