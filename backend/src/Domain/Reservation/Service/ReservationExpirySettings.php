<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Service;

use Doctrine\DBAL\Connection;

final class ReservationExpirySettings
{
    public function __construct(
        public readonly bool $enabled,
        public readonly int $ttlSeconds,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('RESERVATION_PENDING_TTL_SECONDS must be positive.');
        }
    }

    public function requireActivation(Connection $connection): void
    {
        $activated = false !== $connection->fetchOne('SELECT 1 FROM reservation_expiry_activation WHERE singleton = TRUE');
        if ($this->enabled && !$activated) {
            throw new \RuntimeException('Reservation expiry must be activated before it is enabled.');
        }
        if (!$this->enabled && $activated) {
            throw new \RuntimeException('Reservation expiry must remain enabled after activation.');
        }
    }
}
