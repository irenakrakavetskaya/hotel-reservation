<?php

declare(strict_types=1);

use App\Domain\Hotel\Repository\RoomTypeRepository;
use App\Domain\Rate\Service\RateRecomputeJob;
use App\Kernel;
use Doctrine\DBAL\Connection;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (!isset($argv) || 3 !== count($argv)) {
    throw new \InvalidArgumentException('Expected rate worker arguments.');
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

try {
    $connection = $container->get(Connection::class);
    $roomType = $container->get(RoomTypeRepository::class)->find((int) $argv[1]);
    if (null === $roomType) {
        throw new \RuntimeException('Test room type not found.');
    }
    fwrite(STDOUT, sprintf("READY:%d:%d\n", $connection->fetchOne('SELECT pg_backend_pid()'), $roomType->getBasePrice()));
    if ("GO\n" !== fgets(STDIN)) {
        throw new \RuntimeException('Test synchronization failed.');
    }
    $container->get(RateRecomputeJob::class)->run(new \DateTimeImmutable($argv[2]));
    fwrite(STDOUT, "DONE\n");
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    $kernel->shutdown();
}
