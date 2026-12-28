<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Repository;

use App\Domain\Reservation\Entity\RoomTypeInventory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RoomTypeInventory>
 *
 * Read-side + pre-population methods for room_type_inventory. The
 * transactional reserve/release writes tied to an actual booking live on
 * ReservationRepository, not here — see
 * `.claude/skills/reservation-domain/SKILL.md`.
 */
class RoomTypeInventoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoomTypeInventory::class);
    }

    /**
     * Implements the exact query from docs/IMPLEMENTATION_PLAN.md §1 /
     * the original design doc's "Data model" section.
     *
     * @return array<string, array{total_inventory: int, total_reserved: int}> keyed by date (Y-m-d)
     *
     * The end date is exclusive so callers can pass a reservation's
     * checkout date without reserving it.
     */
    public function findAvailability(
        int $hotelId,
        int $roomTypeId,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): array {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT date, total_inventory, total_reserved
                FROM room_type_inventory
                WHERE hotel_id = :hotelId
                  AND room_type_id = :roomTypeId
                  AND date >= :startDate
                  AND date < :endDate
                ORDER BY date
                SQL,
            [
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'startDate' => $startDate->format('Y-m-d'),
                'endDate' => $endDate->format('Y-m-d'),
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[$row['date']] = [
                'total_inventory' => (int) $row['total_inventory'],
                'total_reserved' => (int) $row['total_reserved'],
            ];
        }

        return $result;
    }

    /**
     * Used by the scheduled pre-population job (docs/IMPLEMENTATION_PLAN.md
     * §1, §8 step 2) that extends the rolling ~2-year inventory window.
     *
     * Deliberately upserts only `total_inventory`, never `total_reserved` —
     * this must never clobber the live reservation count for a date that
     * already has bookings against it.
     */
    public function upsertInventoryDay(int $hotelId, int $roomTypeId, \DateTimeImmutable $date, int $totalInventory): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                VALUES (:hotelId, :roomTypeId, :date, :totalInventory, 0, now())
                ON CONFLICT (hotel_id, room_type_id, date)
                DO UPDATE SET total_inventory = EXCLUDED.total_inventory, updated_at = now()
                SQL,
            [
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'date' => $date->format('Y-m-d'),
                'totalInventory' => $totalInventory,
            ],
        );

    }

    /**
     * Same upsert as {@see upsertInventoryDay()} but for an entire date
     * range in one round trip via `generate_series`, rather than one
     * statement per day. The room inventory reconciler calls this within
     * the room change transaction and invalidates caches after commit.
     */
    public function upsertInventoryWindow(
        int $hotelId,
        int $roomTypeId,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        int $totalInventory,
    ): void {
        $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                SELECT :hotelId, :roomTypeId, series.day::date, :totalInventory, 0, now()
                FROM generate_series(:startDate::date, :endDate::date, interval '1 day') AS series(day)
                ON CONFLICT (hotel_id, room_type_id, date)
                DO UPDATE SET total_inventory = EXCLUDED.total_inventory, updated_at = now()
                SQL,
            [
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'startDate' => $startDate->format('Y-m-d'),
                'endDate' => $endDate->format('Y-m-d'),
                'totalInventory' => $totalInventory,
            ],
        );

    }

}
