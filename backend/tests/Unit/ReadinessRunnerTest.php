<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\System\Service\ReadinessRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReadinessRunnerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/readiness-test-' . bin2hex(random_bytes(12));
        mkdir($this->directory . '/bin', 0700, true);
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/bin/console');
        rmdir($this->directory . '/bin');
        rmdir($this->directory);
    }

    public function testSuccessfulProbe(): void
    {
        file_put_contents($this->directory . '/bin/console', '<?php exit(0);');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertTrue((new ReadinessRunner($this->directory, $logger))->isReady());
    }

    public function testFailedProbe(): void
    {
        file_put_contents($this->directory . '/bin/console', '<?php exit(1);');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Readiness probe failed or timed out.');

        self::assertFalse((new ReadinessRunner($this->directory, $logger))->isReady());
    }

    public function testHungProbeTimesOut(): void
    {
        file_put_contents($this->directory . '/bin/console', '<?php sleep(30);');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Readiness probe failed or timed out.');
        $started = microtime(true);

        self::assertFalse((new ReadinessRunner($this->directory, $logger))->isReady());
        self::assertLessThan(12, microtime(true) - $started);
    }
}
