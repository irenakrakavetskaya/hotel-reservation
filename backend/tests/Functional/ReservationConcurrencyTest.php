<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Reservation\Dto\CreateReservationRequest;
use App\Domain\Reservation\Service\ReservationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The concurrency test described in docs/IMPLEMENTATION_PLAN.md §9 — "the
 * highest-value test in the whole system". Each simulated request runs in
 * its own OS process (see Support/concurrent_reservation_worker.php) with
 * its own PostgreSQL connection, started at (approximately) the same
 * wall-clock instant, so this exercises genuinely concurrent transactions
 * against the real `check_room_count` constraint rather than sequential
 * calls inside a single PHPUnit process.
 *
 * Uses `proc_open` (not `pcntl_fork`) so this runs in CI images that don't
 * ship the pcntl extension — see `.claude/skills/reservation-domain/SKILL.md`.
 */
final class ReservationConcurrencyTest extends WebTestCase
{
    private const WORKER_SCRIPT = __DIR__ . '/Support/concurrent_reservation_worker.php';
    private const SERVICE_WORKER_SCRIPT = __DIR__ . '/Support/concurrent_reservation_service_worker.php';

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        // getContainer() alone boots the kernel, and this test never needs
        // an HTTP client, so plain bootKernel()/getContainer() is fine here
        // (unlike ReservationControllerTest, which also calls createClient()).
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('TRUNCATE TABLE room_type_rate, room_type_inventory, reservation, room_type, hotel, app_user RESTART IDENTITY CASCADE');
    }

    /**
     * total_inventory=10 => check_room_count ceiling (10*1.1)::int = 11.
     * Fire 15 concurrent booking attempts of 1 room each for the same date
     * and assert exactly 11 succeed, the rest are rejected by the DB
     * constraint, and the final total_reserved never exceeds the ceiling —
     * true no matter what the application logic does or doesn't check
     * beforehand.
     */
    public function testRealPostgresLastRoomConcurrencyNeverExceedsTheOverbookingCeiling(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 10, totalReserved: 0);

        $workerCount = 15;
        $expectedCeiling = 11;

        $reservationIds = [];
        for ($i = 0; $i < $workerCount; ++$i) {
            $reservationIds[] = Uuid::v7()->toRfc4122();
        }

        $results = $this->runConcurrently(
            $reservationIds,
            $hotelId,
            $roomTypeId,
            startDate: '2027-03-01',
            endDate: '2027-03-02',
            roomCount: 1,
        );

        self::assertSame($workerCount, $results['success'] + $results['conflict'] + $results['other']);
        self::assertSame(0, $results['other'], 'No worker should fail with an error other than the expected check_room_count conflict.');
        self::assertSame($expectedCeiling, $results['success'], 'Exactly the overbooking ceiling worth of requests should succeed.');
        self::assertSame($workerCount - $expectedCeiling, $results['conflict']);

        $finalTotalReserved = $this->totalReservedFor($hotelId, $roomTypeId, '2027-03-01');
        self::assertSame($expectedCeiling, $finalTotalReserved);
        self::assertLessThanOrEqual(intdiv(10 * 11, 10), $finalTotalReserved, 'The DB constraint must never be violated, even under concurrency.');

        self::assertSame($expectedCeiling, $this->reservationCount());
    }

    /**
     * The idempotency guarantee (CLAUDE.md invariant #1) must hold even
     * when retries of the *same* reservationID race each other, not just
     * when they arrive sequentially. Exactly one reservation row must be
     * created and inventory must be incremented exactly once.
     */
    public function testConcurrentRetriesWithTheSameReservationIdCreateExactlyOneReservation(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 10, totalReserved: 0);

        $workerCount = 10;
        $sharedReservationId = Uuid::v7()->toRfc4122();
        $reservationIds = array_fill(0, $workerCount, $sharedReservationId);

        $results = $this->runConcurrently(
            $reservationIds,
            $hotelId,
            $roomTypeId,
            startDate: '2027-04-01',
            endDate: '2027-04-02',
            roomCount: 1,
        );

        // ON CONFLICT (id) DO NOTHING means every worker's transaction
        // commits successfully — only the first to win the race actually
        // inserts a row and touches inventory.
        self::assertSame(0, $results['other']);
        self::assertSame($workerCount, $results['success']);

        self::assertSame(1, $this->reservationCount());
        self::assertSame(1, $this->totalReservedFor($hotelId, $roomTypeId, '2027-04-01'));
    }

    #[DataProvider('retryBoundaryProvider')]
    public function testServiceRetryReturnsConcurrentWinnerBeforeNewBookingChecks(int $retryOffset): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(1, 0);
        $start = (new \DateTimeImmutable('today'))->modify('+10 days');
        $this->seedServiceBookingDay($hotelId, $roomTypeId, $start);
        $id = Uuid::v7()->toRfc4122();
        $retryStart = $start->modify(sprintf('%+d days', $retryOffset));
        [$process, $pipes] = $this->startServiceWorker($id, $hotelId, $roomTypeId, $retryStart);

        try {
            self::assertStringStartsWith('READY:', (string) fgets($pipes[1]));
            $request = new CreateReservationRequest();
            $request->reservationId = $id;
            $request->hotelId = $hotelId;
            $request->roomTypeId = $roomTypeId;
            $request->startDate = $start->format('Y-m-d');
            $request->endDate = $start->modify('+1 day')->format('Y-m-d');
            $request->roomCount = 1;
            $winner = self::getContainer()->get(ReservationService::class)->createReservation($request, 1);
            fwrite($pipes[0], "GO\n");
            fclose($pipes[0]);
            $retry = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $error);
            if (0 === $retryOffset) {
                self::assertSame($winner->getId()->toRfc4122(), $retry['id']);
                self::assertSame($winner->getTotalPrice(), $retry['totalPrice']);
            } else {
                self::assertSame('reservation_id_reused', $retry['error']);
            }
            self::assertSame(1, $this->reservationCount());
            self::assertSame(1, $this->totalReservedFor($hotelId, $roomTypeId, $start->format('Y-m-d')));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /** @return iterable<string, array{int}> */
    public static function retryBoundaryProvider(): iterable
    {
        yield 'sold-out same stay' => [0];
        yield 'past start date' => [-11];
        yield 'missing rates' => [20];
    }

    public function testServiceRetryWaitsForAnUncommittedWinner(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(1, 0);
        $start = (new \DateTimeImmutable('today'))->modify('+10 days');
        $this->seedServiceBookingDay($hotelId, $roomTypeId, $start);
        $id = Uuid::v7()->toRfc4122();
        [$process, $pipes] = $this->startServiceWorker($id, $hotelId, $roomTypeId, $start);
        $connection = self::getContainer()->get(Connection::class);

        try {
            $ready = (string) fgets($pipes[1]);
            self::assertStringStartsWith('READY:', $ready);
            $workerPid = (int) substr($ready, 6);
            $connection->beginTransaction();
            $connection->executeStatement(
                "INSERT INTO reservation (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at) VALUES (:id, 1, :h, :r, :s, :e, 1, 'pending', 10000, now(), now())",
                ['id' => $id, 'h' => $hotelId, 'r' => $roomTypeId, 's' => $start->format('Y-m-d'), 'e' => $start->modify('+1 day')->format('Y-m-d')],
            );
            $connection->executeStatement('UPDATE room_type_inventory SET total_reserved = 1 WHERE room_type_id = :r AND date = :d', ['r' => $roomTypeId, 'd' => $start->format('Y-m-d')]);
            fwrite($pipes[0], "GO\n");
            fclose($pipes[0]);
            $deadline = microtime(true) + 10;
            do {
                $connection->executeStatement('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $connection->fetchOne("SELECT CASE WHEN wait_event_type = 'Lock' THEN 1 ELSE 0 END FROM pg_stat_activity WHERE pid = :pid", ['pid' => $workerPid]);
                if (1 === $waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $waiting, 'Retry did not wait for the in-flight reservation.');
            $connection->commit();
            $retry = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $error);
            self::assertSame($id, $retry['id']);
            self::assertSame(10000, $retry['totalPrice']);
            self::assertSame(1, $this->reservationCount());
            self::assertSame(1, $this->totalReservedFor($hotelId, $roomTypeId, $start->format('Y-m-d')));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testConcurrentDifferentOwnerGetsForbiddenBeforeStayComparison(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(1, 0);
        self::getContainer()->get(Connection::class)->executeStatement("INSERT INTO app_user (email, roles, password) VALUES ('other-worker@example.com', '[]'::jsonb, 'x')");
        $start = (new \DateTimeImmutable('today'))->modify('+10 days');
        $this->seedServiceBookingDay($hotelId, $roomTypeId, $start);
        $id = Uuid::v7()->toRfc4122();
        [$process, $pipes] = $this->startServiceWorker($id, $hotelId, $roomTypeId, $start->modify('+20 days'), 2);

        try {
            self::assertStringStartsWith('READY:', (string) fgets($pipes[1]));
            $request = new CreateReservationRequest();
            $request->reservationId = $id;
            $request->hotelId = $hotelId;
            $request->roomTypeId = $roomTypeId;
            $request->startDate = $start->format('Y-m-d');
            $request->endDate = $start->modify('+1 day')->format('Y-m-d');
            $request->roomCount = 1;
            self::getContainer()->get(ReservationService::class)->createReservation($request, 1);
            fwrite($pipes[0], "GO\n");
            fclose($pipes[0]);
            $retry = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $error);
            self::assertSame('forbidden', $retry['error']);
            self::assertSame(1, $this->reservationCount());
            self::assertSame(1, $this->totalReservedFor($hotelId, $roomTypeId, $start->format('Y-m-d')));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /** @return array{resource, array<int, resource>} */
    private function startServiceWorker(string $id, int $hotelId, int $roomTypeId, \DateTimeImmutable $start, int $userId = 1): array
    {
        $process = proc_open(
            [\PHP_BINARY, self::SERVICE_WORKER_SCRIPT, $id, (string) $hotelId, (string) $roomTypeId, $start->format('Y-m-d'), $start->modify('+1 day')->format('Y-m-d'), (string) $userId],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 15);

        return [$process, $pipes];
    }

    private function seedServiceBookingDay(int $hotelId, int $roomTypeId, \DateTimeImmutable $date): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $parameters = ['h' => $hotelId, 'r' => $roomTypeId, 'd' => $date->format('Y-m-d')];
        $connection->executeStatement('INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at) VALUES (:h, :r, :d, 1, 0, now()) ON CONFLICT (hotel_id, room_type_id, date) DO UPDATE SET total_inventory = 1, total_reserved = 0', $parameters);
        $connection->executeStatement('INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (:h, :r, :d, 10000, now())', $parameters);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function fractionalCeilingProvider(): iterable
    {
        // [totalInventory, alreadyReserved, expectedFinalReserved]
        yield 'inventory 5 (5.5 must floor to 5)' => [5, 4, 5];
        yield 'inventory 15 (16.5 must floor to 16)' => [15, 14, 16];
        yield 'inventory 1 (1.1 floors to 1)' => [1, 0, 1];
        yield 'inventory 2 (2.2 floors to 2)' => [2, 0, 2];
        yield 'inventory 9 (9.9 must floor to 9, not round to 10)' => [9, 7, 9];
        yield 'inventory 11 (12.1 floors to 12)' => [11, 10, 12];
        yield 'inventory 19 (20.9 must floor to 20, not round to 21)' => [19, 18, 20];
    }

    #[DataProvider('fractionalCeilingProvider')]
    public function testFractionalCeilingIsFlooredUnderConcurrency(int $totalInventory, int $alreadyReserved, int $expectedFinal): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: $totalInventory, totalReserved: $alreadyReserved);

        $workerCount = 6;
        $reservationIds = [];
        for ($i = 0; $i < $workerCount; ++$i) {
            $reservationIds[] = Uuid::v7()->toRfc4122();
        }

        $results = $this->runConcurrently($reservationIds, $hotelId, $roomTypeId, '2027-03-01', '2027-03-02', 1);

        $expectedSuccess = $expectedFinal - $alreadyReserved;
        self::assertSame(0, $results['other']);
        self::assertSame($expectedSuccess, $results['success']);
        self::assertSame($workerCount - $expectedSuccess, $results['conflict']);
        self::assertSame($expectedFinal, $this->totalReservedFor($hotelId, $roomTypeId, '2027-03-01'));
    }

    /**
     * Multi-night stays are all-or-nothing: with room on night 1 but none on
     * night 2 (fractional ceiling), no request may succeed and night 1 must
     * not leak a partial hold. With room on both nights exactly one wins.
     */
    public function testMultiNightStayIsAllOrNothingAtTheFractionalCeiling(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 5, totalReserved: 0);
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                VALUES
                    (:h, :r, '2027-05-01', 5, 4, now()),
                    (:h, :r, '2027-05-02', 5, 5, now()),
                    (:h, :r, '2027-06-01', 5, 4, now()),
                    (:h, :r, '2027-06-02', 5, 4, now())
                SQL,
            ['h' => $hotelId, 'r' => $roomTypeId],
        );

        $blocked = $this->runConcurrently([Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()], $hotelId, $roomTypeId, '2027-05-01', '2027-05-03', 1);
        self::assertSame(0, $blocked['success']);
        self::assertSame(0, $blocked['other']);
        self::assertSame(4, $this->totalReservedFor($hotelId, $roomTypeId, '2027-05-01'));
        self::assertSame(5, $this->totalReservedFor($hotelId, $roomTypeId, '2027-05-02'));

        $open = $this->runConcurrently([Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()], $hotelId, $roomTypeId, '2027-06-01', '2027-06-03', 1);
        self::assertSame(1, $open['success']);
        self::assertSame(2, $open['conflict']);
        self::assertSame(5, $this->totalReservedFor($hotelId, $roomTypeId, '2027-06-01'));
        self::assertSame(5, $this->totalReservedFor($hotelId, $roomTypeId, '2027-06-02'));
    }

    /**
     * The constraint is the guarantee: a direct write past the floored
     * ceiling must be rejected even when the app check is bypassed.
     */
    public function testConstraintRejectsRoundedUpCeiling(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 5, totalReserved: 5);

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $connection->executeStatement(
            'UPDATE room_type_inventory SET total_reserved = 6 WHERE hotel_id = :h AND room_type_id = :r',
            ['h' => $hotelId, 'r' => $roomTypeId],
        );
    }

    public function testForeignKeyRejectsReservationForUnknownUser(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 5, totalReserved: 0);

        $this->expectException(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class);
        $this->insertReservation(Uuid::v7()->toRfc4122(), 999999, $hotelId, $roomTypeId);
    }

    public function testForeignKeyRestrictsDeletingUserWithReservations(): void
    {
        ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId] = $this->seedInventory(totalInventory: 5, totalReserved: 0);
        $this->insertReservation(Uuid::v7()->toRfc4122(), 1, $hotelId, $roomTypeId);

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        // Postgres reports RESTRICT as SQLSTATE 23001, which DBAL doesn't map to the FK exception.
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->expectExceptionMessage('fk_reservation_user');
        $connection->executeStatement('DELETE FROM app_user WHERE id = 1');
    }

    private function insertReservation(string $id, int $userId, int $hotelId, int $roomTypeId): void
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO reservation
                    (id, user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at)
                VALUES
                    (:id, :userId, :hotelId, :roomTypeId, '2027-01-01', '2027-01-02', 1, 'pending', 1000, now(), now())
                SQL,
            ['id' => $id, 'userId' => $userId, 'hotelId' => $hotelId, 'roomTypeId' => $roomTypeId],
        );
    }

    /**
     * @param list<string> $reservationIds one entry per worker; repeat the
     *                                     same id to test concurrent idempotency
     *
     * @return array{success: int, conflict: int, other: int}
     */
    private function runConcurrently(
        array $reservationIds,
        int $hotelId,
        int $roomTypeId,
        string $startDate,
        string $endDate,
        int $roomCount,
    ): array {
        $databaseUrl = (string) ($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        self::assertNotSame('', $databaseUrl, 'DATABASE_URL must be set for the concurrency test to spawn worker processes.');

        // Give every worker the same start line, slightly in the future, so
        // they line up and genuinely overlap instead of racing to boot.
        $startAt = microtime(true) + 0.3;
        $env = [
            'DATABASE_URL' => $databaseUrl,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ];

        $processes = [];
        foreach ($reservationIds as $reservationId) {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $command = [
                \PHP_BINARY,
                self::WORKER_SCRIPT,
                $databaseUrl,
                (string) $startAt,
                (string) $hotelId,
                (string) $roomTypeId,
                $startDate,
                $endDate,
                (string) $roomCount,
                $reservationId,
                '1',
            ];

            $handle = proc_open($command, $descriptors, $pipes, null, $env);
            self::assertIsResource($handle, 'Failed to spawn concurrency worker process.');

            $processes[] = ['handle' => $handle, 'pipes' => $pipes];
        }

        $results = ['success' => 0, 'conflict' => 0, 'other' => 0];
        foreach ($processes as $process) {
            $stdout = stream_get_contents($process['pipes'][1]);
            $stderr = stream_get_contents($process['pipes'][2]);
            fclose($process['pipes'][1]);
            fclose($process['pipes'][2]);

            $exitCode = proc_close($process['handle']);

            match ($exitCode) {
                0 => $results['success']++,
                1 => $results['conflict']++,
                default => $results['other']++,
            };

            if (!in_array($exitCode, [0, 1], true)) {
                fwrite(STDERR, sprintf("Worker exited %d\nstdout: %s\nstderr: %s\n", $exitCode, (string) $stdout, (string) $stderr));
            }
        }

        return $results;
    }

    /**
     * @return array{hotelId: int, roomTypeId: int}
     */
    private function seedInventory(int $totalInventory, int $totalReserved): array
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        // Workers book as user id 1 (identity restarts after the TRUNCATE in setUp).
        $connection->executeStatement(
            "INSERT INTO app_user (email, roles, password) VALUES ('worker@example.com', '[]'::jsonb, 'x')",
        );

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO hotel (name, address, city, country, star_rating, description, amenities, created_at, updated_at)
                VALUES ('Hotel Concurrency Test', 'Street 42', 'City', 'Country', 4, 'desc', '[]'::jsonb, now(), now())
                SQL,
        );
        $hotelId = (int) $connection->lastInsertId();

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO room_type (hotel_id, name, description, max_occupancy, base_price, amenities, created_at, updated_at)
                VALUES (:hotelId, 'Standard', 'desc', 2, 10000, '[]'::jsonb, now(), now())
                SQL,
            ['hotelId' => $hotelId],
        );
        $roomTypeId = (int) $connection->lastInsertId();

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                VALUES
                    (:hotelId, :roomTypeId, '2027-03-01', :totalInventory, :totalReserved, now()),
                    (:hotelId, :roomTypeId, '2027-04-01', :totalInventory, :totalReserved, now())
                SQL,
            [
                'hotelId' => $hotelId,
                'roomTypeId' => $roomTypeId,
                'totalInventory' => $totalInventory,
                'totalReserved' => $totalReserved,
            ],
        );

        return ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId];
    }

    private function totalReservedFor(int $hotelId, int $roomTypeId, string $date): int
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        $value = $connection->fetchOne(
            'SELECT total_reserved FROM room_type_inventory WHERE hotel_id = :hotelId AND room_type_id = :roomTypeId AND date = :date',
            ['hotelId' => $hotelId, 'roomTypeId' => $roomTypeId, 'date' => $date],
        );

        return false === $value ? 0 : (int) $value;
    }

    private function reservationCount(): int
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return (int) $connection->fetchOne('SELECT COUNT(*) FROM reservation');
    }
}
