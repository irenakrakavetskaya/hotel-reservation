<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpFactory;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Process\Process;

final class ComposeDsnTest extends TestCase
{
    public function testDatabaseComponentsRoundTrip(): void
    {
        $dsn = $this->runDsn('database', [
            'APP_DB_USER' => 'user@domain',
            'APP_DB_PASSWORD' => 'p%40:@/?# ö',
            'APP_DB_NAME' => 'hotel/test',
        ]);
        $params = (new DsnParser())->parse($dsn);

        self::assertSame('user@domain', $params['user']);
        self::assertSame('p%40:@/?# ö', $params['password']);
        self::assertSame('hotel/test', $params['dbname']);
    }

    public function testAmqpComponentsRoundTrip(): void
    {
        $dsn = $this->runDsn('amqp', [
            'APP_AMQP_USER' => 'user@domain',
            'APP_AMQP_PASSWORD' => 'p%40:@/?# ö',
            'APP_AMQP_VHOST' => '/',
        ]);
        $factory = $this->createMock(AmqpFactory::class);
        $factory->expects(self::once())
            ->method('createConnection')
            ->with(self::callback(static fn(array $options): bool => 'user@domain' === $options['login']
                && 'p%40:@/?# ö' === $options['password']
                && '/' === $options['vhost']))
            ->willThrowException(new \RuntimeException('Stop before connecting.'));

        $connection = Connection::fromDsn($dsn, [], $factory);
        $this->expectExceptionMessage('Stop before connecting.');
        $connection->channel();
    }

    public function testMissingOrAmbiguousInputsFail(): void
    {
        foreach ([
            ['APP_DB_USER' => 'user', 'APP_DB_PASSWORD' => '', 'APP_DB_NAME' => 'db'],
            ['APP_DB_USER' => 'user', 'APP_DB_PASSWORD' => 'pass', 'APP_DB_NAME' => 'db', 'DATABASE_URL' => 'postgresql://example'],
            ['APP_DB_USER' => "\xff", 'APP_DB_PASSWORD' => 'pass', 'APP_DB_NAME' => 'db'],
        ] as $environment) {
            $process = $this->process('database', $environment);
            $process->run();
            self::assertFalse($process->isSuccessful());
            self::assertSame('', $process->getOutput());
        }
    }

    public function testConsoleStartsWithRawComposeComponents(): void
    {
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', 'debug:config', 'doctrine', 'dbal', '--resolve-env'],
            null,
            [
                'APP_ENV' => 'dev',
                'APP_DEBUG' => '1',
                'APP_SECRET' => 'test',
                'REDIS_URL' => 'redis://127.0.0.1:6379',
                'JWT_PASSPHRASE' => 'test',
                'APP_DB_USER' => 'user@domain',
                'APP_DB_PASSWORD' => 'p%40:@/?# ö',
                'APP_DB_NAME' => 'hotel/test',
                'DATABASE_URL' => false,
                'APP_AMQP_USER' => 'user',
                'APP_AMQP_PASSWORD' => 'pass',
                'APP_AMQP_VHOST' => '/',
                'MESSENGER_REPORT_TRANSPORT_DSN' => false,
            ],
        );
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    /** @param array<string, string> $environment */
    private function runDsn(string $type, array $environment): string
    {
        $process = $this->process($type, $environment);
        $process->mustRun();

        return $process->getOutput();
    }

    /** @param array<string, string> $environment */
    private function process(string $type, array $environment): Process
    {
        return new Process(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/compose-dsn.php', $type],
            null,
            $environment + ['DATABASE_URL' => false, 'MESSENGER_REPORT_TRANSPORT_DSN' => false],
        );
    }
}
