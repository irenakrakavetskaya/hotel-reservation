<?php

declare(strict_types=1);

use App\Domain\Reservation\Exception\ReservationExpiredException;
use App\Domain\Reservation\Repository\ReservationRepository;
use App\Domain\Reservation\Service\ReservationExpirySettings;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (!isset($argv) || 3 !== count($argv) || !in_array($argv[2], ['pay', 'cancel'], true)) {
    throw new \InvalidArgumentException('Expected reservation ID and pay or cancel.');
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(Connection::class);
$repository = new ReservationRepository($container->get(ManagerRegistry::class), new ReservationExpirySettings(true, 900));

try {
    fwrite(STDOUT, "READY:" . $connection->fetchOne('SELECT pg_backend_pid()') . "\n");
    if ("GO\n" !== fgets(STDIN)) {
        throw new \RuntimeException('Test synchronization failed.');
    }
    $id = Uuid::fromString($argv[1]);
    $reservation = 'pay' === $argv[2] ? $repository->settlePayment($id, true) : $repository->cancel($id);
    fwrite(STDOUT, json_encode(['status' => $reservation->getStatus()->value], JSON_THROW_ON_ERROR) . "\n");
} catch (ReservationExpiredException) {
    fwrite(STDOUT, json_encode(['error' => 'reservation_expired'], JSON_THROW_ON_ERROR) . "\n");
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    $kernel->shutdown();
}
