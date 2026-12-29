<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Assistant\Exception\AssistantUnavailableException;
use App\Domain\Assistant\Service\AssistantResponderInterface;
use App\Tests\Functional\Support\CreatesTokens;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AssistantControllerTest extends WebTestCase
{
    use CreatesTokens;

    private const CONVERSATION_ID = '0190b0c0-1234-7abc-8def-0123456789ab';

    private KernelBrowser $client;
    private string $userToken;
    private MockObject&AssistantResponderInterface $responder;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('TRUNCATE TABLE app_user RESTART IDENTITY CASCADE');

        /** @var CacheItemPoolInterface $history */
        $history = self::getContainer()->get('cache.assistant_history_test');
        $history->clear();
        /** @var CacheItemPoolInterface $limiters */
        $limiters = self::getContainer()->get('cache.rate_limiter_test');
        $limiters->clear();

        $this->userToken = $this->tokenFor('assistant-user@example.com', ['ROLE_USER']);
        $this->responder = self::createMock(AssistantResponderInterface::class);
        self::getContainer()->set(AssistantResponderInterface::class, $this->responder);
    }

    protected function tearDown(): void
    {
        self::getContainer()->get('cache.assistant_history_test')->clear();
        self::getContainer()->get('cache.rate_limiter_test')->clear();
        parent::tearDown();
    }

    public function testRequiresAuthenticationAndRejectsInvalidInputBeforeCallingTheAssistant(): void
    {
        $this->responder->expects(self::never())->method('reply');

        $this->post(null, ['conversationId' => self::CONVERSATION_ID, 'message' => 'Hello']);
        self::assertResponseStatusCodeSame(401);

        $this->post($this->userToken, ['conversationId' => 'invalid', 'message' => 'Hello']);
        self::assertResponseStatusCodeSame(422);

        $this->post($this->userToken, ['conversationId' => self::CONVERSATION_ID, 'message' => str_repeat('a', 1001)]);
        self::assertResponseStatusCodeSame(422);

        $this->post($this->userToken, ['conversationId' => self::CONVERSATION_ID, 'message' => '   ']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testHistoryIsLimitedToTheUserAndConversation(): void
    {
        $calls = [];
        $this->responder->expects(self::exactly(8))
            ->method('reply')
            ->willReturnCallback(function (string $message, array $history) use (&$calls): string {
                $calls[] = [$message, $history];
                if (8 === count($calls)) {
                    return 'A separate conversation.';
                }

                return 'Answer ' . count($calls);
            });

        for ($i = 1; $i <= 7; ++$i) {
            $this->post($this->userToken, ['conversationId' => self::CONVERSATION_ID, 'message' => 'Question ' . $i]);
            self::assertResponseIsSuccessful();
        }

        $otherUserToken = $this->tokenFor('assistant-other@example.com', ['ROLE_USER']);
        $this->post($otherUserToken, ['conversationId' => self::CONVERSATION_ID, 'message' => 'Another user']);
        self::assertResponseIsSuccessful();

        $expectedCalls = [];
        $history = [];
        for ($i = 1; $i <= 7; ++$i) {
            $expectedCalls[] = ['Question ' . $i, array_slice($history, -5)];
            $history[] = ['Question ' . $i, 'Answer ' . $i];
        }
        $expectedCalls[] = ['Another user', []];
        self::assertSame($expectedCalls, $calls);
    }

    public function testReturns429AfterThePerUserMinuteLimit(): void
    {
        $this->responder->expects(self::exactly(10))->method('reply')->willReturn('ok');

        for ($i = 0; $i < 11; ++$i) {
            $this->post($this->userToken, ['conversationId' => self::CONVERSATION_ID, 'message' => 'Hello']);
        }

        self::assertResponseStatusCodeSame(429);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testMapsAssistantFailuresTo503WithoutLeakingUpstreamDetails(): void
    {
        $this->responder->expects(self::once())
            ->method('reply')
            ->willThrowException(new AssistantUnavailableException(new \RuntimeException('private upstream detail')));

        $this->post($this->userToken, ['conversationId' => self::CONVERSATION_ID, 'message' => 'Hello']);

        self::assertResponseStatusCodeSame(503);
        self::assertStringNotContainsString('private upstream detail', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array{conversationId: string, message: string} $body
     */
    private function post(?string $token, array $body): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $this->client->request('POST', '/v1/assistant', server: $server, content: json_encode($body, JSON_THROW_ON_ERROR));
    }
}
