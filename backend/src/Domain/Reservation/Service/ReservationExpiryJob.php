<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Service;

use App\Domain\Reservation\Exception\ReservationExpiryFailureException;
use App\Domain\Reservation\Repository\ReservationRepository;
use Psr\Log\LoggerInterface;

final class ReservationExpiryJob
{
    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly ReservationExpirySettings $settings,
        private readonly ExpiryCacheOutbox $outbox,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): int
    {
        if (!$this->settings->enabled) {
            throw new \LogicException('Reservation expiry is disabled.');
        }

        $failed = [];
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            try {
                if (null === $this->reservations->expireNext($failed)) {
                    break;
                }
            } catch (ReservationExpiryFailureException $e) {
                $failed[] = $e->reservationId;
                $this->logger->error('Could not expire reservation.', ['reservationId' => $e->reservationId, 'exception' => $e]);
            }
        }

        return count($failed) + $this->outbox->flush();
    }
}
