<?php

declare(strict_types=1);

use App\Domain\Rate\Repository\RoomTypeRateRepository;
use App\Domain\Reservation\Dto\CreateReservationRequest;
use App\Domain\Reservation\Entity\Reservation;
use App\Domain\Reservation\Repository\ReservationRepository;
use App\Domain\Reservation\Service\ReservationService;
use App\Infrastructure\Cache\ReadCacheVersionService;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (!isset($argv) || 6 !== count($argv)) {
    throw new \InvalidArgumentException('Expected reservation worker arguments.');
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(Connection::class);
$repository = new class ($container->get(ManagerRegistry::class), $connection) extends ReservationRepository {
    private bool $paused = false;

    public function __construct(ManagerRegistry $registry, private readonly Connection $connection)
    {
        parent::__construct($registry);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = LockMode::NONE, ?int $lockVersion = null): ?Reservation
    {
        $result = parent::find($id, $lockMode, $lockVersion);
        if (!$this->paused && null === $result) {
            $this->paused = true;
            fwrite(STDOUT, "READY:" . $this->connection->fetchOne('SELECT pg_backend_pid()') . "\n");
            if ("GO\n" !== fgets(STDIN)) {
                throw new \RuntimeException('Test synchronization failed.');
            }
        }

        return $result;
    }
};

try {
    $request = new CreateReservationRequest();
    $request->reservationId = $argv[1];
    $request->hotelId = (int) $argv[2];
    $request->roomTypeId = (int) $argv[3];
    $request->startDate = $argv[4];
    $request->endDate = $argv[5];
    $request->roomCount = 1;
    $service = new ReservationService(
        $repository,
        $container->get(RoomTypeRateRepository::class),
        $container->get(ReadCacheVersionService::class),
    );
    $reservation = $service->createReservation($request, 1);
    fwrite(STDOUT, json_encode([
        'id' => $reservation->getId()->toRfc4122(),
        'totalPrice' => $reservation->getTotalPrice(),
    ], JSON_THROW_ON_ERROR) . "\n");
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    $kernel->shutdown();
}
