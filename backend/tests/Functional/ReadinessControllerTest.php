<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\System\Service\ReadinessRunner;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReadinessControllerTest extends WebTestCase
{
    public function testHealthReturnsNoStoreAndUnavailableOnProbeFailure(): void
    {
        $client = static::createClient();
        $runner = $this->createMock(ReadinessRunner::class);
        $runner->expects(self::exactly(2))->method('isReady')->willReturnOnConsecutiveCalls(true, false);
        self::getContainer()->set(ReadinessRunner::class, $runner);

        $client->disableReboot();
        $client->request('GET', '/internal/health');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['status' => 'ready'], json_decode((string) $client->getResponse()->getContent(), true));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));

        $client->request('GET', '/internal/health');
        self::assertResponseStatusCodeSame(503);
        self::assertSame(['status' => 'unavailable'], json_decode((string) $client->getResponse()->getContent(), true));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }
}
