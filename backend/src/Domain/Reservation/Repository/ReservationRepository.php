<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Repository;

use App\Domain\Payment\Exception\ReservationPaymentStateException;
use App\Domain\Reservation\Entity\Reservation;
use App\Domain\Reservation\Entity\ReservationStatus;
use App\Domain\Reservation\Exception\InsufficientInventoryException;
use App\Domain\Reservation\Exception\ReservationCancellationConflictException;
use App\Domain\Reservation\Exception\ReservationNotFoundException;
use App\Domain\Reservation\Exception\ReservationExpiredException;
use App\Domain\Reservation\Exception\ReservationExpiryFailureException;
use App\Domain\Reservation\Service\ReservationExpirySettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Reservation>
 *
 * This is where the system's core correctness guarantee lives. Read
 * `.claude/skills/reservation-domain/SKILL.md` and
 * docs/IMPLEMENTATION_PLAN.md §3 before changing anything below.
 */
class ReservationRepository extends ServiceEntityRepository
{
    /** Postgres SQLSTATE for a CHECK constraint violation. */
    private const SQLSTATE_CHECK_VIOLATION = '23514';

    public function __construct(ManagerRegistry $registry, private readonly ReservationExpirySettings $expirySettings)
    {
        parent::__construct($registry, Reservation::class);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = LockMode::NONE, ?int $lockVersion = null): ?Reservation
    {
        return parent::find($id, $lockMode, $lockVersion);
    }

    /** @return list<Reservation> */
    public function findForUser(int $userId): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.userId = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('r.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Creates a reservation and holds the corresponding inventory in one
     * transaction. Safe to call twice with a Reservation carrying the same
     * `id` (the idempotency key) — the second call is a no-op that returns
     * the reservation created by the first call.
     *
     * Write order is deliberate and differs slightly from the simplified
     * pseudocode in docs/IMPLEMENTATION_PLAN.md §3: the reservation INSERT
     * happens FIRST (via `ON CONFLICT (id) DO NOTHING`), and the inventory
     * UPDATE only runs if that insert actually created a new row (1, not 0,
     * rows affected). This ordering is what makes retries safe against
     * *double-incrementing* inventory, not just against duplicate
     * reservation rows — checking availability before inserting (the plan's
     * original order) does not, on its own, protect against a network-retry
     * of an already-succeeded booking incrementing total_reserved twice.
     *
     * If the inventory UPDATE violates `check_room_count`, Postgres raises
     * and the whole transaction — including the INSERT — rolls back, so a
     * request that would overbook never leaves a stray reservation row
     * behind either.
     *
     * @param callable(): int $calculateTotalPrice
     *
     * @throws InsufficientInventoryException if fulfilling this reservation
     *                                         would exceed the 10% overbooking ceiling
     */
    public function create(Reservation $reservation, callable $calculateTotalPrice): Reservation
    {
        $conn = $this->getEntityManager()->getConnection();
        $this->expirySettings->requireActivation($conn);
        $conn->beginTransaction();

        try {
            // Round deadlines up to a whole second so DBAL can hydrate them without shortening the hold.
            $inserted = $conn->executeStatement(
                <<<'SQL'
                    INSERT INTO reservation
                        (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at, expires_at)
                    VALUES
                        (:id, :userId, :hotelId, :roomTypeId, :startDate, :endDate, :roomCount, :status, :totalPrice, CURRENT_TIMESTAMP(0), CURRENT_TIMESTAMP(0),
                         CASE WHEN :expiryEnabled = 1 THEN date_trunc('second', clock_timestamp()) + interval '1 second' + CAST(:ttlSeconds AS integer) * interval '1 second' ELSE NULL END)
                    ON CONFLICT (id) DO NOTHING
                    SQL,
                [
                    'id' => $reservation->getId()->toRfc4122(),
                    'userId' => $reservation->getUserId(),
                    'hotelId' => $reservation->getHotelId(),
                    'roomTypeId' => $reservation->getRoomTypeId(),
                    'startDate' => $reservation->getStartDate()->format('Y-m-d'),
                    'endDate' => $reservation->getEndDate()->format('Y-m-d'),
                    'roomCount' => $reservation->getRoomCount(),
                    'status' => $reservation->getStatus()->value,
                    'totalPrice' => $reservation->getTotalPrice(),
                    'expiryEnabled' => (int) $this->expirySettings->enabled,
                    'ttlSeconds' => $this->expirySettings->ttlSeconds,
                ],
            );

            if (1 === $inserted) {
                $totalPrice = $calculateTotalPrice();
                $conn->executeStatement(
                    'UPDATE reservation SET total_price = :totalPrice WHERE id = :id',
                    ['totalPrice' => $totalPrice, 'id' => $reservation->getId()->toRfc4122()],
                );
                // Newly created — this is the only branch that should ever
                // touch total_reserved. A retry of an already-processed
                // reservationID hits 0-rows-affected above and skips this,
                // so total_reserved is incremented exactly once per
                // reservation no matter how many times the client retries.
                $updatedInventoryRows = $conn->executeStatement(
                    <<<'SQL'
                        UPDATE room_type_inventory
                        SET total_reserved = total_reserved + :roomCount, updated_at = now()
                        WHERE hotel_id = :hotelId
                          AND room_type_id = :roomTypeId
                          AND date >= :startDate
                          AND date < :endDate
                        SQL,
                    [
                        'roomCount' => $reservation->getRoomCount(),
                        'hotelId' => $reservation->getHotelId(),
                        'roomTypeId' => $reservation->getRoomTypeId(),
                        'startDate' => $reservation->getStartDate()->format('Y-m-d'),
                        'endDate' => $reservation->getEndDate()->format('Y-m-d'),
                    ],
                );
                if ($reservation->getStartDate()->diff($reservation->getEndDate())->days !== $updatedInventoryRows) {
                    throw InsufficientInventoryException::forRequest(
                        $reservation->getHotelId(),
                        $reservation->getRoomTypeId(),
                        $reservation->getStartDate(),
                        $reservation->getEndDate(),
                        $reservation->getRoomCount(),
                    );
                }
                // If any row in that date range would push total_reserved
                // past (total_inventory * 1.1), Postgres throws here and the
                // catch block below rolls back the INSERT too.
            }

            $conn->commit();
        } catch (DbalException $e) {
            $conn->rollBack();

            $missingHotelOrRoomType = $e instanceof ForeignKeyConstraintViolationException
                && false === $conn->fetchOne(
                    'SELECT 1 WHERE EXISTS (SELECT 1 FROM hotel WHERE id = :hotelId) AND EXISTS (SELECT 1 FROM room_type WHERE id = :roomTypeId)',
                    ['hotelId' => $reservation->getHotelId(), 'roomTypeId' => $reservation->getRoomTypeId()],
                );

            if (($e instanceof DriverException && self::SQLSTATE_CHECK_VIOLATION === $e->getSQLState()) || $missingHotelOrRoomType) {
                throw InsufficientInventoryException::forRequest(
                    $reservation->getHotelId(),
                    $reservation->getRoomTypeId(),
                    $reservation->getStartDate(),
                    $reservation->getEndDate(),
                    $reservation->getRoomCount(),
                    previous: $e,
                );
            }

            throw $e;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        // Either we just created it, or a prior call with the same
        // reservationID already did — either way, return the row that's
        // actually in the database now rather than the in-memory object,
        // so a retry gets back exactly what the first call produced.
        $this->getEntityManager()->clear();

        return $this->find($reservation->getId())
            ?? throw new \LogicException('Reservation should exist immediately after create().');
    }

    /**
     * Cancels a reservation and releases its held inventory in one
     * transaction. Idempotent: canceling an already-canceled reservation is
     * a no-op rather than double-releasing inventory.
     *
     * Uses SELECT ... FOR UPDATE rather than the constraint-only approach
     * used in create() — cancellation isn't the hot contention path that
     * booking is, so the simpler locked-read-then-write pattern is fine
     * here. See docs/IMPLEMENTATION_PLAN.md §3.
     *
     * @throws ReservationNotFoundException
     */
    public function cancel(Uuid $id): Reservation
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->beginTransaction();
        $row = null;

        try {
            $row = $conn->fetchAssociative(
                'SELECT * FROM reservation WHERE id = :id FOR UPDATE',
                ['id' => $id->toRfc4122()],
            );

            if (false === $row) {
                throw ReservationNotFoundException::forId($id);
            }

            if (!in_array($row['status'], [ReservationStatus::Canceled->value, ReservationStatus::Expired->value], true)) {
                $conn->executeStatement(
                    'UPDATE reservation SET status = :status, updated_at = CURRENT_TIMESTAMP(0) WHERE id = :id',
                    ['status' => ReservationStatus::Canceled->value, 'id' => $id->toRfc4122()],
                );

                // A rejected reservation already released its inventory.
                if (ReservationStatus::Rejected->value !== $row['status']) {
                    $this->releaseInventory($conn, $row);
                }
            }
            // else: already canceled — commit as a no-op, don't release
            // inventory twice.

            $conn->commit();
        } catch (DbalException $e) {
            $conn->rollBack();

            if ($e instanceof DriverException && self::SQLSTATE_CHECK_VIOLATION === $e->getSQLState() && is_array($row)) {
                throw ReservationCancellationConflictException::forRequest(
                    (int) $row['hotel_id'],
                    (int) $row['room_type_id'],
                    new \DateTimeImmutable((string) $row['start_date']),
                    new \DateTimeImmutable((string) $row['end_date']),
                    (int) $row['room_count'],
                    previous: $e,
                );
            }

            throw $e;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $this->getEntityManager()->clear();

        return $this->find($id) ?? throw ReservationNotFoundException::forId($id);
    }

    /**
     * Settles payment for a reservation in a single transaction.
     *
     * Allowed transitions:
     * - pending -> paid      (approved=true)
     * - pending -> rejected  (approved=false)
     *
     * Idempotent when the reservation already has the same final status.
     *
     * @throws ReservationNotFoundException
     * @throws ReservationExpiredException when the payment deadline has passed
     * @throws ReservationPaymentStateException when current status cannot
     *                                          transition to requested final status
     */
    public function settlePayment(Uuid $id, bool $approved): Reservation
    {
        $requestedStatus = $approved ? ReservationStatus::Paid : ReservationStatus::Rejected;
        $conn = $this->getEntityManager()->getConnection();
        $this->expirySettings->requireActivation($conn);
        $conn->beginTransaction();

        try {
            $row = $conn->fetchAssociative(
                'SELECT * FROM reservation WHERE id = :id FOR UPDATE',
                ['id' => $id->toRfc4122()],
            );

            if (false === $row) {
                throw ReservationNotFoundException::forId($id);
            }

            $currentStatus = ReservationStatus::from((string) $row['status']);

            if (ReservationStatus::Expired === $currentStatus) {
                throw new ReservationExpiredException();
            }
            if (ReservationStatus::Pending === $currentStatus) {
                if ($this->expirySettings->enabled) {
                    if (null === $row['expires_at']) {
                        throw new \RuntimeException('An active pending reservation has no expiry deadline.');
                    }
                    if (false !== $conn->fetchOne('SELECT 1 FROM reservation WHERE id = :id AND expires_at <= clock_timestamp()', ['id' => $id->toRfc4122()])) {
                        throw new ReservationExpiredException();
                    }
                }
                $conn->executeStatement(
                    'UPDATE reservation SET status = :status, updated_at = CURRENT_TIMESTAMP(0) WHERE id = :id',
                    ['status' => $requestedStatus->value, 'id' => $id->toRfc4122()],
                );

                // A declined payment must not keep holding rooms.
                if (ReservationStatus::Rejected === $requestedStatus) {
                    $this->releaseInventory($conn, $row);
                }
            } elseif ($currentStatus !== $requestedStatus) {
                throw ReservationPaymentStateException::forStatus($id, $currentStatus, $requestedStatus);
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $this->getEntityManager()->clear();

        return $this->find($id) ?? throw ReservationNotFoundException::forId($id);
    }

    /**
     * @param list<string> $excludedIds
     * @return string|null ID of an expired reservation, or null when no unlocked row remains
     * @throws \LogicException when expiry is disabled
     * @throws ReservationExpiryFailureException when releasing a selected reservation fails
     */
    public function expireNext(array $excludedIds): ?string
    {
        if (!$this->expirySettings->enabled) {
            throw new \LogicException('Reservation expiry is disabled.');
        }
        $conn = $this->getEntityManager()->getConnection();
        $this->expirySettings->requireActivation($conn);
        $conn->beginTransaction();
        $row = false;

        try {
            $sql = "SELECT * FROM reservation WHERE status = 'pending' AND expires_at <= clock_timestamp()";
            $parameters = [];
            $types = [];
            if ([] !== $excludedIds) {
                $sql .= ' AND id NOT IN (:excluded)';
                $parameters['excluded'] = $excludedIds;
                $types['excluded'] = ArrayParameterType::STRING;
            }
            $row = $conn->fetchAssociative($sql . ' ORDER BY expires_at, id LIMIT 1 FOR UPDATE SKIP LOCKED', $parameters, $types);
            if (false === $row) {
                $conn->commit();

                return null;
            }

            $conn->executeStatement("UPDATE reservation SET status = 'expired', updated_at = clock_timestamp() WHERE id = :id", ['id' => $row['id']]);
            $this->releaseInventory($conn, $row);
            $conn->executeStatement(
                'INSERT INTO reservation_expiry_cache_outbox (hotel_id, room_type_id) VALUES (:hotelId, :roomTypeId)',
                ['hotelId' => (int) $row['hotel_id'], 'roomTypeId' => (int) $row['room_type_id']],
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            if (is_array($row)) {
                throw new ReservationExpiryFailureException((string) $row['id'], $e);
            }

            throw $e;
        }

        $this->getEntityManager()->clear();

        return (string) $row['id'];
    }

    /**
     * @param array<string, mixed> $row reservation row (hotel_id, room_type_id, start_date, end_date, room_count)
     *
     * @throws ReservationCancellationConflictException when not every night's inventory row was updated
     */
    private function releaseInventory(Connection $conn, array $row): void
    {
        $updatedInventoryRows = $conn->executeStatement(
            <<<'SQL'
                UPDATE room_type_inventory
                SET total_reserved = total_reserved - :roomCount, updated_at = now()
                WHERE hotel_id = :hotelId
                  AND room_type_id = :roomTypeId
                  AND date >= :startDate
                  AND date < :endDate
                SQL,
            [
                'roomCount' => (int) $row['room_count'],
                'hotelId' => (int) $row['hotel_id'],
                'roomTypeId' => (int) $row['room_type_id'],
                'startDate' => $row['start_date'],
                'endDate' => $row['end_date'],
            ],
        );

        $expectedNights = (new \DateTimeImmutable((string) $row['start_date']))
            ->diff(new \DateTimeImmutable((string) $row['end_date']))
            ->days;

        if ($expectedNights !== $updatedInventoryRows) {
            throw ReservationCancellationConflictException::forRequest(
                (int) $row['hotel_id'],
                (int) $row['room_type_id'],
                new \DateTimeImmutable((string) $row['start_date']),
                new \DateTimeImmutable((string) $row['end_date']),
                (int) $row['room_count'],
            );
        }
    }
}
