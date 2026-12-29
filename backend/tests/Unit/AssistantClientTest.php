<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Assistant\Exception\AssistantUnavailableException;
use App\Domain\Assistant\Service\AssistantClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AssistantClientTest extends TestCase
{
    public function testSendsTheMessageAndHistoryWithTheInternalSecret(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('http://assistant:3001/chat', $url);
            self::assertContains('X-Internal-Secret: shared-secret', $options['headers']);
            self::assertSame([
                'message' => 'Any rooms?',
                'history' => [['Hello', 'Welcome.']],
            ], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));

            return new MockResponse('{"reply":"There are rooms."}');
        });

        self::assertSame(
            'There are rooms.',
            (new AssistantClient($http, 'shared-secret', 'http://assistant:3001/'))->reply('Any rooms?', [['Hello', 'Welcome.']]),
        );
    }

    public function testRejectsUpstreamFailuresAndMalformedReplies(): void
    {
        foreach ([
            new MockResponse('{"error":"unavailable"}', ['http_code' => 502]),
            new MockResponse('not-json'),
            new MockResponse('{"reply":""}'),
        ] as $response) {
            $client = new AssistantClient(new MockHttpClient($response), 'shared-secret', 'http://assistant:3001');

            try {
                $client->reply('Hello', []);
                self::fail('Expected the assistant failure to be reported.');
            } catch (AssistantUnavailableException $exception) {
                self::assertSame('The assistant is temporarily unavailable.', $exception->getMessage());
            }
        }
    }
}
