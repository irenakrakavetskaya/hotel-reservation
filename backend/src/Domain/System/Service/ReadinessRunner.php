<?php

declare(strict_types=1);

namespace App\Domain\System\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ReadinessRunner
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly LoggerInterface $logger,
    ) {}

    public function isReady(): bool
    {
        $process = proc_open(
            ['timeout', '-s', 'KILL', '5', PHP_BINDIR . '/php', $this->projectDir . '/bin/console', 'app:readiness:probe', '--no-interaction'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->projectDir,
        );
        if (!is_resource($process)) {
            $this->logger->error('Unable to start readiness probe.');

            return false;
        }

        if (0 !== proc_close($process)) {
            $this->logger->error('Readiness probe failed or timed out.');

            return false;
        }

        return true;
    }
}
