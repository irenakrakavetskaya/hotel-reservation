<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Rate\Service\PriceCalculator;
use App\Domain\Rate\Service\RateRecomputeJob;
use App\Domain\Rate\Repository\RoomTypeRateRepository;
use App\Domain\Hotel\Dto\RoomTypeRequest;
use App\Domain\Hotel\Repository\RoomTypeRepository;
use App\Domain\Hotel\Service\HotelService;
use App\Domain\Hotel\Service\RoomTypeService;
use App\Domain\Reservation\Repository\RoomTypeInventoryRepository;
use App\Domain\Reservation\Service\InventoryPrepopulationJob;
use App\Domain\Reservation\Service\InventoryReconciler;
use App\Infrastructure\Cache\CacheScopes;
use App\Infrastructure\Cache\ArrayCacheVersionCounter;
use App\Infrastructure\Cache\ReadCacheVersionService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RateRecomputeJobTest extends KernelTestCase
{
    private const BASE_PRICE = 10000;

    private int $hotelId;
    private int $roomTypeId;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->today = new \DateTimeImmutable('today');

        $db = $this->connection();
        $db->executeStatement('TRUNCATE TABLE room_type_rate, room_type_inventory, reservation, room, room_type, hotel, app_user RESTART IDENTITY CASCADE');
        $db->executeStatement("INSERT INTO hotel (name, address, city, country, star_rating, description, amenities, created_at, updated_at) VALUES ('H', 'a', 'c', 'x', 3, 'd', '[]'::jsonb, now(), now())");
        $this->hotelId = (int) $db->lastInsertId();
        $db->executeStatement(
            "INSERT INTO room_type (hotel_id, name, description, max_occupancy, base_price, amenities, created_at, updated_at) VALUES (:h, 'Standard', 'd', 2, :p, '[]'::jsonb, now(), now())",
            ['h' => $this->hotelId, 'p' => self::BASE_PRICE],
        );
        $this->roomTypeId = (int) $db->lastInsertId();
    }

    public function testSkipsRoomTypesWithoutACompleteInventoryWindow(): void
    {
        $this->seedInventory(10, days: 100);

        $this->job()->run($this->today);

        self::assertSame(0, $this->rateCount());
    }

    public function testWritesOneRatePerDayAndPricesFollowOccupancy(): void
    {
        $this->seedInventory(10);
        $calculator = new PriceCalculator();
        $low = $this->today->modify('+1 day');
        $full = $this->today->modify('+2 days');
        $this->setReserved($low, 0);
        $this->setReserved($full, 10);

        $this->job()->run($this->today);

        self::assertSame(InventoryPrepopulationJob::WINDOW_DAYS + 1, $this->rateCount());
        self::assertSame($calculator->calculate(self::BASE_PRICE, 0.0), $this->rateFor($low));
        self::assertSame($calculator->calculate(self::BASE_PRICE, 1.0), $this->rateFor($full));
        self::assertGreaterThan($this->rateFor($low), $this->rateFor($full));
    }

    public function testRerunReflectsNewOccupancyWithoutDuplicatingRates(): void
    {
        $this->seedInventory(10);
        $day = $this->today->modify('+5 days');

        $this->job()->run($this->today);
        $before = $this->rateFor($day);

        $this->setReserved($day, 10);
        $this->job()->run($this->today);

        self::assertSame(InventoryPrepopulationJob::WINDOW_DAYS + 1, $this->rateCount());
        self::assertGreaterThan($before, $this->rateFor($day));
        self::assertSame((new PriceCalculator())->calculate(self::BASE_PRICE, 1.0), $this->rateFor($day));
    }

    public function testZeroCapacityDaysArePricedAsEmpty(): void
    {
        $this->seedInventory(0);

        $this->job()->run($this->today);

        self::assertSame((new PriceCalculator())->calculate(self::BASE_PRICE, 0.0), $this->rateFor($this->today));
    }

    public function testPriceUpdateRepricesExistingDaysAndRemovesRatesForMissingInventory(): void
    {
        $this->seedInventory(2, days: 1);
        $missing = $this->today->modify('+2 days');
        $past = $this->today->modify('-1 day');
        foreach ([$this->today, $missing, $past] as $date) {
            $this->connection()->executeStatement(
                'INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (:h, :r, :d, 1234, now())',
                ['h' => $this->hotelId, 'r' => $this->roomTypeId, 'd' => $date->format('Y-m-d')],
            );
        }
        $otherId = (int) $this->connection()->fetchOne(
            "INSERT INTO room_type (hotel_id, name, max_occupancy, base_price, amenities, created_at, updated_at) VALUES (:h, 'Other', 2, 10000, '[]'::jsonb, now(), now()) RETURNING id",
            ['h' => $this->hotelId],
        );
        $this->connection()->executeStatement(
            'INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (:h, :r, :d, 4567, now())',
            ['h' => $this->hotelId, 'r' => $otherId, 'd' => $missing->format('Y-m-d')],
        );

        $request = new RoomTypeRequest();
        $request->name = 'Standard';
        $request->maxOccupancy = 2;
        $request->basePrice = 20000;
        self::getContainer()->get(RoomTypeService::class)->updateRoomType($this->hotelId, $this->roomTypeId, $request);

        self::assertSame(17000, $this->rateFor($this->today));
        self::assertSame(17000, $this->rateFor($this->today->modify('+1 day')));
        self::assertFalse($this->connection()->fetchOne(
            'SELECT price FROM room_type_rate WHERE room_type_id = :r AND date = :d',
            ['r' => $this->roomTypeId, 'd' => $missing->format('Y-m-d')],
        ));
        self::assertSame(1234, $this->rateFor($past));
        self::assertSame(4567, (int) $this->connection()->fetchOne('SELECT price FROM room_type_rate WHERE room_type_id = :r', ['r' => $otherId]));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT count(*) FROM room_type_inventory WHERE room_type_id = :r', ['r' => $this->roomTypeId]));
    }

    public function testFailedRepriceRollsBackBasePriceAndDoesNotInvalidateCaches(): void
    {
        $this->seedInventory(1, days: 0);
        $this->setReserved($this->today, 1);
        $this->connection()->executeStatement(
            'INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (:h, :r, :d, 10000, now())',
            ['h' => $this->hotelId, 'r' => $this->roomTypeId, 'd' => $this->today->format('Y-m-d')],
        );
        $versions = self::getContainer()->get(ReadCacheVersionService::class);
        $rateScope = CacheScopes::rateRead($this->hotelId, $this->roomTypeId);
        $availabilityScope = CacheScopes::availabilityRead($this->hotelId, $this->roomTypeId);
        $rateVersion = $versions->getVersion($rateScope);
        $availabilityVersion = $versions->getVersion($availabilityScope);
        $request = new RoomTypeRequest();
        $request->name = 'Standard';
        $request->maxOccupancy = 2;
        $request->basePrice = 2147483647;

        try {
            self::getContainer()->get(RoomTypeService::class)->updateRoomType($this->hotelId, $this->roomTypeId, $request);
            self::fail('An out-of-range calculated rate must fail.');
        } catch (DriverException) {
            self::assertSame(self::BASE_PRICE, (int) $this->connection()->fetchOne('SELECT base_price FROM room_type WHERE id = :id', ['id' => $this->roomTypeId]));
            self::assertSame(10000, $this->rateFor($this->today));
            self::assertSame($rateVersion, $versions->getVersion($rateScope));
            self::assertSame($availabilityVersion, $versions->getVersion($availabilityScope));
        }
    }

    public function testFailedInitialPricingRollsBackRoomTypeAndInventory(): void
    {
        $container = self::getContainer();
        $versions = $container->get(ReadCacheVersionService::class);
        $scope = CacheScopes::roomTypeRead($this->hotelId);
        $version = $versions->getVersion($scope);
        $rateRepository = $this->createMock(RoomTypeRateRepository::class);
        $rateRepository->expects(self::once())->method('upsertRate')->willThrowException(new \RuntimeException('Pricing failed.'));
        $job = new RateRecomputeJob(
            $container->get(RoomTypeRepository::class),
            $container->get(RoomTypeInventoryRepository::class),
            $rateRepository,
            new PriceCalculator(),
            $container->get(EntityManagerInterface::class),
            $versions,
            new NullLogger(),
        );
        $service = new RoomTypeService(
            $container->get(RoomTypeRepository::class),
            $container->get(HotelService::class),
            $versions,
            $container->get(InventoryReconciler::class),
            $job,
            $this->connection(),
            $container->get(EntityManagerInterface::class),
        );
        $request = new RoomTypeRequest();
        $request->name = 'Failed creation';
        $request->maxOccupancy = 2;
        $request->basePrice = 10000;

        try {
            $service->createRoomType($this->hotelId, $request);
            self::fail('A failed initial rate must fail room-type creation.');
        } catch (\RuntimeException $e) {
            self::assertSame('Pricing failed.', $e->getMessage());
            self::assertSame(0, (int) $this->connection()->fetchOne("SELECT count(*) FROM room_type WHERE name = 'Failed creation'"));
            self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM room_type_inventory'));
            self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM room_type_rate'));
            self::assertSame($version, $versions->getVersion($scope));
        }
    }

    public function testUnchangedBasePriceStillInvalidatesRateCachesWithoutRepricing(): void
    {
        $this->seedInventory(1, days: 0);
        $versions = self::getContainer()->get(ReadCacheVersionService::class);
        $rateScope = CacheScopes::rateRead($this->hotelId, $this->roomTypeId);
        $availabilityScope = CacheScopes::availabilityRead($this->hotelId, $this->roomTypeId);
        $rateVersion = $versions->getVersion($rateScope);
        $availabilityVersion = $versions->getVersion($availabilityScope);
        $request = new RoomTypeRequest();
        $request->name = 'Renamed';
        $request->maxOccupancy = 2;
        $request->basePrice = self::BASE_PRICE;

        self::getContainer()->get(RoomTypeService::class)->updateRoomType($this->hotelId, $this->roomTypeId, $request);

        self::assertSame(0, $this->rateCount());
        self::assertSame($rateVersion + 1, $versions->getVersion($rateScope));
        self::assertSame($availabilityVersion + 1, $versions->getVersion($availabilityScope));
    }

    public function testStaleRateFillCannotOverwriteTheNewCacheGeneration(): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO room_type_rate (hotel_id, room_type_id, date, price, updated_at) VALUES (:h, :r, :d, 10000, now())',
            ['h' => $this->hotelId, 'r' => $this->roomTypeId, 'd' => $this->today->format('Y-m-d')],
        );
        $versions = new ReadCacheVersionService(new ArrayCacheVersionCounter());
        $cache = new ArrayAdapter();
        $repository = new class (self::getContainer()->get(ManagerRegistry::class), $cache, $versions, $this->connection()) extends RoomTypeRateRepository {
            private bool $firstRead = true;

            public function __construct(ManagerRegistry $registry, ArrayAdapter $cache, private readonly ReadCacheVersionService $versions, private readonly Connection $connection)
            {
                parent::__construct($registry, $cache, $versions);
            }

            public function findForDateRangeUncached(int $hotelId, int $roomTypeId, \DateTimeImmutable $startDate, \DateTimeImmutable $endDate): array
            {
                $rates = parent::findForDateRangeUncached($hotelId, $roomTypeId, $startDate, $endDate);
                if ($this->firstRead) {
                    $this->firstRead = false;
                    $this->connection->executeStatement('UPDATE room_type_rate SET price = 20000 WHERE room_type_id = :r', ['r' => $roomTypeId]);
                    $this->versions->bump(CacheScopes::rateRead($hotelId, $roomTypeId));
                }

                return $rates;
            }
        };
        $end = $this->today->modify('+1 day');
        self::assertSame([$this->today->format('Y-m-d') => 10000], $repository->findForDateRange($this->hotelId, $this->roomTypeId, $this->today, $end));
        self::assertSame([$this->today->format('Y-m-d') => 20000], $repository->findForDateRange($this->hotelId, $this->roomTypeId, $this->today, $end));
    }

    public function testScheduledRecomputeReadsBasePriceAfterAcquiringItsLock(): void
    {
        $this->seedInventory(10);
        $connection = $this->connection();
        $connection->beginTransaction();
        $errorOutput = tmpfile();
        self::assertIsResource($errorOutput);
        $process = null;
        try {
            $connection->executeStatement('UPDATE room_type SET base_price = 20000 WHERE id = :id', ['id' => $this->roomTypeId]);
            $process = proc_open(
                [\PHP_BINARY, __DIR__ . '/Support/concurrent_rate_recompute_worker.php', (string) $this->roomTypeId, $this->today->format('Y-m-d')],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errorOutput],
                $pipes,
            );
            self::assertIsResource($process);
            stream_set_timeout($pipes[1], 15);
            $ready = (string) fgets($pipes[1]);
            self::assertMatchesRegularExpression('/^READY:\d+:10000\n$/', $ready);
            $workerPid = (int) explode(':', $ready)[1];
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
            self::assertSame(1, $waiting, 'Scheduled pricing did not wait for the base-price update.');
            $connection->commit();
            self::assertSame("DONE\n", fgets($pipes[1]));
            fclose($pipes[1]);
            $exitCode = proc_close($process);
            rewind($errorOutput);
            self::assertSame(0, $exitCode, (string) stream_get_contents($errorOutput));
            self::assertSame(17000, $this->rateFor($this->today));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            fclose($errorOutput);
        }
    }

    private function seedInventory(int $capacity, int $days = InventoryPrepopulationJob::WINDOW_DAYS): void
    {
        $this->connection()->executeStatement(
            <<<'SQL'
                INSERT INTO room_type_inventory (hotel_id, room_type_id, date, total_inventory, total_reserved, updated_at)
                SELECT :h, :r, d::date, :c, 0, now()
                FROM generate_series(CAST(:s AS date), CAST(:s AS date) + CAST(:n AS integer), interval '1 day') AS d
                SQL,
            ['h' => $this->hotelId, 'r' => $this->roomTypeId, 'c' => $capacity, 's' => $this->today->format('Y-m-d'), 'n' => $days],
        );
    }

    private function setReserved(\DateTimeImmutable $date, int $reserved): void
    {
        $this->connection()->executeStatement(
            'UPDATE room_type_inventory SET total_reserved = :v WHERE room_type_id = :r AND date = :d',
            ['v' => $reserved, 'r' => $this->roomTypeId, 'd' => $date->format('Y-m-d')],
        );
    }

    private function rateCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM room_type_rate WHERE room_type_id = :r', ['r' => $this->roomTypeId]);
    }

    private function rateFor(\DateTimeImmutable $date): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT price FROM room_type_rate WHERE room_type_id = :r AND date = :d',
            ['r' => $this->roomTypeId, 'd' => $date->format('Y-m-d')],
        );
    }

    private function job(): RateRecomputeJob
    {
        /** @var RateRecomputeJob $job */
        $job = self::getContainer()->get(RateRecomputeJob::class);

        return $job;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
