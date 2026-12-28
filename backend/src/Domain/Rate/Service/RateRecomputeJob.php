<?php

declare(strict_types=1);

namespace App\Domain\Rate\Service;

use App\Domain\Hotel\Repository\RoomTypeRepository;
use App\Domain\Rate\Repository\RoomTypeRateRepository;
use App\Domain\Reservation\Repository\RoomTypeInventoryRepository;
use App\Domain\Reservation\Service\InventoryPrepopulationJob;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Daily job described in docs/IMPLEMENTATION_PLAN.md §4 ("Dynamic
 * pricing") and §8 (build order, step 5): recomputes and upserts
 * room_type_rate for every (hotel, room type, date) in the rolling
 * ~2-year window, based on that date's projected occupancy.
 *
 * Triggered by RecomputeRatesCommand (`app:rates:recompute`), which is
 * wired into Symfony Scheduler — see
 * src/Infrastructure/Scheduler/MainScheduleProvider.php. The command is a
 * thin CLI wrapper; all logic lives here so it's directly unit-testable
 * without booting the console.
 */
final class RateRecomputeJob
{
    /**
     * Matches the inventory pre-population window
     * (InventoryPrepopulationJob::WINDOW_DAYS) — rates only need to exist
     * as far out as inventory does.
     */
    private const WINDOW_DAYS = InventoryPrepopulationJob::WINDOW_DAYS;

    public function __construct(
        private readonly RoomTypeRepository $roomTypeRepository,
        private readonly RoomTypeInventoryRepository $inventoryRepository,
        private readonly RoomTypeRateRepository $rateRepository,
        private readonly PriceCalculator $priceCalculator,
        private readonly EntityManagerInterface $entityManager,
        private readonly ReadCacheVersionService $cacheVersions,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(?\DateTimeImmutable $today = null): void
    {
        $today = $today ?? new \DateTimeImmutable('today');
        $roomTypes = $this->roomTypeRepository->findAll();

        foreach ($roomTypes as $roomType) {
            $hotelId = (int) $roomType->getHotel()->getId();
            $roomTypeId = (int) $roomType->getId();
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();
            try {
                $changed = $this->recomputeForRoomType($hotelId, $roomTypeId, $today, requireComplete: true);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                $this->logger->error(
                    'Rate recompute failed for room type {roomTypeId}: {message}',
                    ['roomTypeId' => $roomTypeId, 'message' => $e->getMessage()],
                );
                throw $e;
            }

            if ($changed) {
                $this->invalidateRates($hotelId, $roomTypeId);
            }
        }
    }

    public function lockBasePrice(int $hotelId, int $roomTypeId): int
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('A transaction is required to lock room-type pricing.');
        }

        $basePrice = $connection->fetchOne(
            'SELECT base_price FROM room_type WHERE hotel_id = :hotelId AND id = :roomTypeId FOR UPDATE',
            ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId],
        );
        if (false === $basePrice) {
            throw new \RuntimeException('Room type not found while recomputing rates.');
        }

        return (int) $basePrice;
    }

    public function recomputeForRoomType(
        int $hotelId,
        int $roomTypeId,
        ?\DateTimeImmutable $today = null,
        bool $requireComplete = false,
    ): bool {
        $today ??= new \DateTimeImmutable('today');
        $end = $today->modify(sprintf('+%d days', self::WINDOW_DAYS + 1));
        $basePrice = $this->lockBasePrice($hotelId, $roomTypeId);
        $availability = $this->inventoryRepository->findAvailability($hotelId, $roomTypeId, $today, $end);
        $expectedDays = self::WINDOW_DAYS + 1;
        if (count($availability) !== $expectedDays) {
            $this->logger->warning(
                'Incomplete inventory window for room type {roomTypeId}: {missingDays} days missing.',
                ['roomTypeId' => $roomTypeId, 'missingDays' => $expectedDays - count($availability)],
            );
            if ($requireComplete) {
                return false;
            }
        }

        foreach ($availability as $date => $day) {
            $occupancyRate = $day['total_inventory'] > 0
                ? $day['total_reserved'] / $day['total_inventory']
                : 0.0;
            $price = $this->priceCalculator->calculate($basePrice, $occupancyRate);
            $this->rateRepository->upsertRate($hotelId, $roomTypeId, new \DateTimeImmutable($date), $price);
        }
        if (!$requireComplete) {
            $missingDates = [];
            for ($date = $today; $date < $end; $date = $date->modify('+1 day')) {
                $key = $date->format('Y-m-d');
                if (!isset($availability[$key])) {
                    $missingDates[] = $key;
                }
            }
            $this->rateRepository->deleteRatesForDates($hotelId, $roomTypeId, $missingDates);
        }

        return true;
    }

    public function invalidateRates(int $hotelId, int $roomTypeId): void
    {
        $this->cacheVersions->bump(CacheScopes::rateRead($hotelId, $roomTypeId));
        $this->cacheVersions->bump(CacheScopes::availabilityRead($hotelId, $roomTypeId));
    }
}
