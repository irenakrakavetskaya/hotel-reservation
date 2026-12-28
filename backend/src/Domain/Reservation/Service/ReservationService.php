<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Service;

use App\Domain\Rate\Repository\RoomTypeRateRepository;
use App\Domain\Reservation\Dto\CreateReservationRequest;
use App\Domain\Reservation\Entity\Reservation;
use App\Domain\Reservation\Entity\ReservationStatus;
use App\Domain\Reservation\Exception\InsufficientInventoryException;
use App\Domain\Reservation\Exception\InvalidReservationStartDateException;
use App\Domain\Reservation\Exception\ReservationIdReusedException;
use App\Domain\Reservation\Exception\ReservationOwnershipException;
use App\Domain\Reservation\Repository\ReservationRepository;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Symfony\Component\Uid\Uuid;

/**
 * Orchestrates reservation creation/cancellation. Controllers call this,
 * never ReservationRepository directly — see
 * `.claude/rules/backend-symfony.md` ("no business logic in controllers").
 */
final class ReservationService
{
    public function __construct(
        private readonly ReservationRepository $reservationRepository,
        private readonly RoomTypeRateRepository $rateRepository,
        private readonly ReadCacheVersionService $cacheVersions,
    ) {}

    /**
     * @throws InsufficientInventoryException if the DB constraint rejects the booking
     */
    public function createReservation(CreateReservationRequest $request, int $userId): Reservation
    {
        $reservationId = Uuid::fromString($request->reservationId);
        $existing = $this->reservationRepository->find($reservationId);
        if (null !== $existing) {
            return $this->validateReuse($existing, $request, $userId);
        }

        $hotelId = $request->getHotelId();
        $roomTypeId = $request->getRoomTypeId();
        $startDate = $request->getStartDate();
        $endDate = $request->getEndDate();
        $roomCount = $request->getRoomCount();

        $reservation = new Reservation(
            id: $reservationId,
            userId: $userId,
            hotelId: $hotelId,
            roomTypeId: $roomTypeId,
            startDate: $startDate,
            endDate: $endDate,
            roomCount: $roomCount,
            totalPrice: 0,
            status: ReservationStatus::Pending,
        );

        $created = $this->reservationRepository->create($reservation, function () use ($hotelId, $roomTypeId, $startDate, $endDate, $roomCount): int {
            if ($startDate < new \DateTimeImmutable('today')) {
                throw new InvalidReservationStartDateException('startDate must be today or later.');
            }

            return $this->calculateTotalPrice($hotelId, $roomTypeId, $startDate, $endDate, $roomCount);
        });
        $this->validateReuse($created, $request, $userId);
        $this->cacheVersions->bump(CacheScopes::availabilityRead($created->getHotelId(), $created->getRoomTypeId()));

        return $created;
    }

    private function validateReuse(Reservation $reservation, CreateReservationRequest $request, int $userId): Reservation
    {
        if ($reservation->getUserId() !== $userId) {
            throw new ReservationOwnershipException();
        }

        if ($reservation->getHotelId() !== $request->getHotelId()
            || $reservation->getRoomTypeId() !== $request->getRoomTypeId()
            || $reservation->getStartDate()->format('Y-m-d') !== $request->getStartDate()->format('Y-m-d')
            || $reservation->getEndDate()->format('Y-m-d') !== $request->getEndDate()->format('Y-m-d')
            || $reservation->getRoomCount() !== $request->getRoomCount()) {
            throw new ReservationIdReusedException();
        }

        return $reservation;
    }

    public function cancelReservation(Uuid $id): Reservation
    {
        $reservation = $this->reservationRepository->cancel($id);
        $this->cacheVersions->bump(CacheScopes::availabilityRead($reservation->getHotelId(), $reservation->getRoomTypeId()));

        return $reservation;
    }

    public function getReservation(Uuid $id): ?Reservation
    {
        return $this->reservationRepository->find($id);
    }

    /** @return list<Reservation> */
    public function listForUser(int $userId): array
    {
        return $this->reservationRepository->findForUser($userId);
    }

    /**
     * Sums the pre-computed per-date rate (docs/IMPLEMENTATION_PLAN.md §4)
     * across the stay, times room count. Never calculates a price live from
     * occupancy here — that's RateRecomputeJob's job, on its own schedule.
     */
    private function calculateTotalPrice(
        int $hotelId,
        int $roomTypeId,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        int $roomCount,
    ): int {
        // Stay nights are [startDate, endDate) — the checkout day itself
        // isn't a booked night.
        $rates = $this->rateRepository->findForDateRangeUncached($hotelId, $roomTypeId, $startDate, $endDate);
        $expectedNights = $startDate->diff($endDate)->days;

        if (count($rates) !== $expectedNights) {
            throw InsufficientInventoryException::forRequest($hotelId, $roomTypeId, $startDate, $endDate, $roomCount);
        }

        $nightlyTotal = array_sum($rates);

        return $nightlyTotal * $roomCount;
    }
}
