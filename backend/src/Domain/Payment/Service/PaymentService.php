<?php

declare(strict_types=1);

namespace App\Domain\Payment\Service;

use App\Domain\Reservation\Entity\Reservation;
use App\Domain\Reservation\Repository\ReservationRepository;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Symfony\Component\Uid\Uuid;

/**
 * Mock payment processor orchestration for v1.
 *
 * The actual reservation status write is delegated to ReservationRepository so
 * all reservation mutations stay in one place.
 */
final class PaymentService
{
    public function __construct(
        private readonly ReservationRepository $reservationRepository,
        private readonly ReadCacheVersionService $cacheVersions,
    ) {}

    public function processReservationPayment(Uuid $reservationId, bool $approved): Reservation
    {
        $reservation = $this->reservationRepository->settlePayment($reservationId, $approved);
        if (!$approved) {
            $this->cacheVersions->bump(CacheScopes::availabilityRead($reservation->getHotelId(), $reservation->getRoomTypeId()));
        }

        return $reservation;
    }
}
