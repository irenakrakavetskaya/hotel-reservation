<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Rate\Repository\RoomTypeRateRepository;
use App\Domain\Hotel\Repository\RoomTypeRepository;
use App\Domain\Reservation\Command\ActivateReservationExpiryCommand;
use App\Domain\Reservation\Dto\AvailabilityQueryRequest;
use App\Domain\Reservation\Dto\CreateReservationRequest;
use App\Domain\Reservation\Exception\ReservationExpiredException;
use App\Domain\Reservation\Repository\ReservationRepository;
use App\Domain\Reservation\Repository\RoomTypeInventoryRepository;
use App\Domain\Reservation\Service\AvailabilityQueryService;
use App\Domain\Reservation\Service\ExpiryCacheOutbox;
use App\Domain\Reservation\Service\ReservationExpiryJob;
use App\Domain\Reservation\Service\ReservationExpirySettings;
use App\Domain\Reservation\Service\ReservationService;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\CacheVersionCounter;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class ReservationExpiryTest extends KernelTestCase
{
    private Connection $connection;
    private ReservationRepository $reservations;
    private TestExpiryCacheCounter $counter;
    private ReservationExpiryJob $job;
    private ExpiryCacheOutbox $outbox;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM reservation_expiry_activation'), 'Expiry tests require an unactivated isolated test database.');
        $this->connection->executeStatement('TRUNCATE TABLE reservation_expiry_cache_outbox, room_type_rate, room_type_inventory, reservation, room_type, hotel, app_user RESTART IDENTITY CASCADE');
        $this->connection->executeStatement("INSERT INTO app_user (email, roles, password) VALUES ('expiry@example.com', '[]'::jsonb, 'x')");
        $this->connection->executeStatement("INSERT INTO hotel (name, address, city, country, star_rating, description, amenities, created_at, updated_at) VALUES ('Expiry', 'Street', 'City', 'Country', 4, 'desc', '[]'::jsonb, now(), now())");
        $this->connection->executeStatement("INSERT INTO room_type (hotel_id, name, description, max_occupancy, base_price, amenities, created_at, updated_at) VALUES (1, 'Standard', 'desc', 2, 10000, '[]'::jsonb, now(), now())");
        $this->connection->executeStatement("INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at) VALUES (1, 1, '2030-01-01', 100, 0, now())");
        $this->connection->executeStatement("INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (1, 1, '2030-01-01', 10000, now())");

        $activation = new CommandTester(new ActivateReservationExpiryCommand($this->connection, new ReservationExpirySettings(false, 900)));
        self::assertSame(0, $activation->execute([]));
        $settings = new ReservationExpirySettings(true, 900);
        $this->reservations = new ReservationRepository(self::getContainer()->get(ManagerRegistry::class), $settings);
        $this->counter = new TestExpiryCacheCounter();
        $this->outbox = new ExpiryCacheOutbox($this->connection, new ReadCacheVersionService($this->counter), new NullLogger());
        $this->job = new ReservationExpiryJob($this->reservations, $settings, $this->outbox, new NullLogger());
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && false !== $this->connection->fetchOne('SELECT 1 FROM reservation_expiry_activation')) {
            $this->connection->executeStatement('ALTER TABLE reservation DROP CONSTRAINT check_pending_reservation_expiry');
            $this->connection->executeStatement('DELETE FROM reservation_expiry_activation');
        }
        parent::tearDown();
    }

    public function testNewDeadlineUsesDatabaseTimeAndRetryDoesNotExtendIt(): void
    {
        $request = new CreateReservationRequest();
        $request->reservationId = Uuid::v7()->toRfc4122();
        $request->hotelId = 1;
        $request->roomTypeId = 1;
        $request->startDate = '2030-01-01';
        $request->endDate = '2030-01-02';
        $request->roomCount = 1;
        $service = new ReservationService($this->reservations, self::getContainer()->get(RoomTypeRateRepository::class), new ReadCacheVersionService($this->counter));

        $created = $service->createReservation($request, 1);
        self::assertNotNull($created->getExpiresAt());
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT CASE WHEN expires_at BETWEEN clock_timestamp() + interval '895 seconds' AND clock_timestamp() + interval '901 seconds' THEN 1 ELSE 0 END FROM reservation WHERE id = ?", [$request->reservationId]));
        $deadline = $created->getExpiresAt()->format('U.u');
        $retry = $service->createReservation($request, 1);
        self::assertSame($deadline, $retry->getExpiresAt()?->format('U.u'));
        self::assertSame(1, $this->reserved());
    }

    public function testActivationBackfillsLegacyHoldsOnceAndEnforcesPendingDeadlines(): void
    {
        $this->connection->executeStatement('ALTER TABLE reservation DROP CONSTRAINT check_pending_reservation_expiry');
        $this->connection->executeStatement('DELETE FROM reservation_expiry_activation');
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement("INSERT INTO reservation (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at) VALUES (?, 1, 1, 1, '2030-01-01', '2030-01-02', 1, 'pending', 10000, now(), now())", [$id]);
        $command = new CommandTester(new ActivateReservationExpiryCommand($this->connection, new ReservationExpirySettings(false, 900)));
        self::assertSame(0, $command->execute([]));
        $deadline = $this->connection->fetchOne('SELECT expires_at FROM reservation WHERE id = ?', [$id]);
        self::assertIsString($deadline);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT CASE WHEN expires_at BETWEEN clock_timestamp() + interval '895 seconds' AND clock_timestamp() + interval '901 seconds' THEN 1 ELSE 0 END FROM reservation WHERE id = ?", [$id]));
        self::assertSame(0, $command->execute([]));
        self::assertSame($deadline, $this->connection->fetchOne('SELECT expires_at FROM reservation WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'reservation'::regclass AND conname = 'check_pending_reservation_expiry'"));
    }

    public function testSuccessfulExpiryInvalidatesWarmedAvailability(): void
    {
        $this->connection->executeStatement('UPDATE room_type_inventory SET total_inventory = 1');
        $this->seedReservation('pending', '-1 minute', true);
        $versions = new ReadCacheVersionService($this->counter);
        $queryService = new AvailabilityQueryService(
            self::getContainer()->get(RoomTypeRepository::class),
            self::getContainer()->get(RoomTypeInventoryRepository::class),
            self::getContainer()->get(RoomTypeRateRepository::class),
            new ArrayAdapter(),
            $versions,
        );
        $query = new AvailabilityQueryRequest();
        $query->startDate = '2030-01-01';
        $query->endDate = '2030-01-02';
        $query->roomCount = '1';
        self::assertFalse($queryService->getAvailability(1, 1, $query)->canBook);
        self::assertSame(0, $this->job->run());
        self::assertTrue($queryService->getAvailability(1, 1, $query)->canBook);
    }

    public function testDisabledExpiryCannotReleaseAReservation(): void
    {
        $id = $this->seedReservation('pending', '-1 minute', true);
        $disabled = new ReservationRepository(self::getContainer()->get(ManagerRegistry::class), new ReservationExpirySettings(false, 900));
        try {
            $disabled->expireNext([]);
            self::fail('Disabled expiry should not run.');
        } catch (\LogicException) {
            self::assertSame('pending', $this->reservationStatus($id));
            self::assertSame(1, $this->reserved());
        }
    }

    public function testOnlyOverduePendingExpiresAndReleaseIsExactlyOnce(): void
    {
        $overdue = $this->seedReservation('pending', '-1 minute', true);
        $future = $this->seedReservation('pending', '+1 hour', true);
        $paid = $this->seedReservation('paid', '-1 hour', true);
        $rejected = $this->seedReservation('rejected', '-1 hour', false);
        $canceled = $this->seedReservation('canceled', '-1 hour', false);
        self::assertSame(3, $this->reserved());
        self::assertSame('pending', $this->reservations->find(Uuid::fromString($overdue))?->getStatus()->value);

        self::assertSame(0, $this->job->run());
        self::assertSame('expired', $this->reservationStatus($overdue));
        self::assertSame('expired', $this->reservations->find(Uuid::fromString($overdue))?->getStatus()->value);
        self::assertSame('pending', $this->reservationStatus($future));
        self::assertSame('paid', $this->reservationStatus($paid));
        self::assertSame('rejected', $this->reservationStatus($rejected));
        self::assertSame('canceled', $this->reservationStatus($canceled));
        self::assertSame(2, $this->reserved());
        self::assertSame(2, $this->counter->getVersion(CacheScopes::availabilityRead(1, 1)));
        self::assertSame(0, $this->job->run());
        $this->reservations->cancel(Uuid::fromString($overdue));
        self::assertSame('expired', $this->reservationStatus($overdue));
        self::assertSame(2, $this->reserved());
    }

    public function testPaymentRejectsDeadlineBeforeAndAfterJobWithoutReleasingTwice(): void
    {
        $id = $this->seedReservation('pending', '-1 minute', true);
        foreach ([true, false] as $approved) {
            try {
                $this->reservations->settlePayment(Uuid::fromString($id), $approved);
                self::fail('Overdue payment should fail.');
            } catch (ReservationExpiredException) {
                self::assertSame('pending', $this->reservationStatus($id));
            }
        }
        self::assertSame(1, $this->reserved());
        self::assertSame(0, $this->job->run());
        try {
            $this->reservations->settlePayment(Uuid::fromString($id), true);
            self::fail('Expired payment should fail.');
        } catch (ReservationExpiredException) {
            self::assertSame(0, $this->reserved());
        }
    }

    public function testFailedReleaseRollsBackAndDoesNotStopOtherReservations(): void
    {
        $broken = $this->seedReservation('pending', '-2 minutes', true, '2030-01-03');
        $good = $this->seedReservation('pending', '-1 minute', true);
        self::assertSame(1, $this->job->run());
        self::assertSame('pending', $this->reservationStatus($broken));
        self::assertSame('expired', $this->reservationStatus($good));
        self::assertSame(0, $this->reserved());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM reservation_expiry_cache_outbox'));
    }

    public function testOutboxRetriesWhenCacheBumpFailsAfterIncrement(): void
    {
        $id = $this->seedReservation('pending', '-1 minute', true);
        $this->counter->failAfterIncrement = true;
        self::assertSame(1, $this->job->run());
        self::assertSame('expired', $this->reservationStatus($id));
        self::assertSame(0, $this->reserved());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM reservation_expiry_cache_outbox'));
        self::assertSame(0, $this->outbox->flush());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM reservation_expiry_cache_outbox'));
        self::assertSame(3, $this->counter->getVersion(CacheScopes::availabilityRead(1, 1)));
    }

    public function testLockedOldestRowDoesNotBlockAnotherAndRunIsLimited(): void
    {
        $ids = [];
        for ($i = 0; $i < 12; ++$i) {
            $ids[] = $this->seedReservation('pending', sprintf('-%d minutes', 30 - $i), true);
        }
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->beginTransaction();
        try {
            $other->fetchOne('SELECT 1 FROM reservation WHERE id = ? FOR UPDATE', [$ids[0]]);
            self::assertSame(0, $this->job->run());
            self::assertSame('pending', $this->reservationStatus($ids[0]));
            self::assertSame(10, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM reservation WHERE status = 'expired'"));
        } finally {
            $other->rollBack();
            $other->close();
        }
        self::assertSame(0, $this->job->run());
        self::assertSame(0, $this->reserved());
    }

    public function testPaymentChecksDatabaseTimeAfterWaitingForReservationLock(): void
    {
        $id = $this->seedReservation('pending', '+1 hour', true);
        $this->connection->beginTransaction();
        [$process, $pipes] = $this->startWorker($id, 'pay');
        try {
            $this->connection->fetchOne('SELECT 1 FROM reservation WHERE id = ? FOR UPDATE', [$id]);
            $pid = $this->releaseWorker($pipes);
            $this->assertWorkerIsWaiting($pid);
            $this->connection->executeStatement("UPDATE reservation SET expires_at = date_trunc('second', clock_timestamp()) + interval '1 second' WHERE id = ?", [$id]);
            $deadline = microtime(true) + 10;
            do {
                $expired = (int) $this->connection->fetchOne('SELECT CASE WHEN clock_timestamp() >= expires_at THEN 1 ELSE 0 END FROM reservation WHERE id = ?', [$id]);
                if (1 !== $expired) {
                    usleep(10000);
                }
            } while (1 !== $expired && microtime(true) < $deadline);
            self::assertSame(1, $expired, 'Database clock did not reach the deadline.');
            $this->connection->commit();
            $result = $this->finishWorker($process, $pipes);
            self::assertSame('reservation_expired', $result['error']);
            self::assertSame('pending', $this->reservationStatus($id));
            self::assertSame(0, $this->job->run());
            self::assertSame(0, $this->reserved());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testCancellationWaitingForExpiryDoesNotReleaseAgain(): void
    {
        $id = $this->seedReservation('pending', '-1 minute', true);
        $this->connection->beginTransaction();
        [$process, $pipes] = $this->startWorker($id, 'cancel');
        try {
            self::assertSame($id, $this->reservations->expireNext([]));
            $pid = $this->releaseWorker($pipes);
            $this->assertWorkerIsWaiting($pid);
            $this->connection->commit();
            $result = $this->finishWorker($process, $pipes);
            self::assertSame('expired', $result['status']);
            self::assertSame(0, $this->reserved());
            self::assertSame(0, $this->outbox->flush());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /** @return array{resource, array<int, resource>} */
    private function startWorker(string $id, string $action): array
    {
        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/Support/concurrent_reservation_expiry_worker.php', $id, $action],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 15);

        return [$process, $pipes];
    }

    /** @param array<int, resource> $pipes */
    private function releaseWorker(array $pipes): int
    {
        $ready = (string) fgets($pipes[1]);
        self::assertStringStartsWith('READY:', $ready);
        fwrite($pipes[0], "GO\n");
        fclose($pipes[0]);

        return (int) substr($ready, 6);
    }

    private function assertWorkerIsWaiting(int $pid): void
    {
        $deadline = microtime(true) + 10;
        do {
            $this->connection->executeStatement('SELECT pg_stat_clear_snapshot()');
            $waiting = (int) $this->connection->fetchOne("SELECT CASE WHEN wait_event_type = 'Lock' THEN 1 ELSE 0 END FROM pg_stat_activity WHERE pid = ?", [$pid]);
            if (1 === $waiting) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertSame(1, $waiting, 'Worker did not wait for the reservation lock.');
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     * @return array<string, string>
     */
    private function finishWorker($process, array $pipes): array
    {
        $result = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $error);

        return $result;
    }

    private function seedReservation(string $status, string $offset, bool $held, string $startDate = '2030-01-01'): string
    {
        $id = Uuid::v7()->toRfc4122();
        $endDate = (new \DateTimeImmutable($startDate))->modify('+1 day')->format('Y-m-d');
        $this->connection->executeStatement(
            "INSERT INTO reservation (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at, expires_at) VALUES (:id, 1, 1, 1, :start, :end, 1, :status, 10000, now(), now(), clock_timestamp() + CAST(:offset AS interval))",
            ['id' => $id, 'start' => $startDate, 'end' => $endDate, 'status' => $status, 'offset' => $offset],
        );
        if ($held) {
            $this->connection->executeStatement('UPDATE room_type_inventory SET total_reserved = total_reserved + 1 WHERE date = :date', ['date' => $startDate]);
        }

        return $id;
    }

    private function reservationStatus(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM reservation WHERE id = ?', [$id]);
    }

    private function reserved(): int
    {
        return (int) $this->connection->fetchOne("SELECT total_reserved FROM room_type_inventory WHERE date = '2030-01-01'");
    }
}

final class TestExpiryCacheCounter implements CacheVersionCounter
{
    /** @var array<string, int> */
    private array $versions = [];
    public bool $failAfterIncrement = false;

    public function getVersion(string $scope): int
    {
        return $this->versions[$scope] ?? 1;
    }

    public function bump(string $scope): int
    {
        $version = $this->versions[$scope] = $this->getVersion($scope) + 1;
        if ($this->failAfterIncrement) {
            $this->failAfterIncrement = false;
            throw new \RuntimeException('Simulated failure after the cache bump.');
        }

        return $version;
    }
}
