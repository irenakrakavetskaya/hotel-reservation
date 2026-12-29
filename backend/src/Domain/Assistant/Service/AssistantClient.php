<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Service;

use App\Domain\Assistant\Exception\AssistantUnavailableException;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AssistantClient implements AssistantResponderInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $internalSecret,
        private readonly string $serviceUrl,
    ) {}

    /**
     * @param list<array{string, string}> $history
     */
    public function reply(string $message, array $history): string
    {
        try {
            $response = $this->httpClient->request('POST', rtrim($this->serviceUrl, '/') . '/chat', [
                'headers' => ['X-Internal-Secret' => $this->internalSecret],
                'json' => ['message' => $message, 'history' => $history],
                'timeout' => 50,
                'max_duration' => 50,
            ]);
            if (200 !== $response->getStatusCode()) {
                throw new AssistantUnavailableException();
            }
            $payload = $response->toArray(false);
        } catch (TransportExceptionInterface|DecodingExceptionInterface $exception) {
            throw new AssistantUnavailableException($exception);
        }

        $reply = $payload['reply'] ?? null;
        if (!is_string($reply) || '' === trim($reply)) {
            throw new AssistantUnavailableException();
        }

        return $reply;
    }
}
