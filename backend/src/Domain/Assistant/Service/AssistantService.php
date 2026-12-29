<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Service;

use App\Domain\Assistant\Dto\AssistantRequest;
use App\Domain\Assistant\Dto\AssistantResponse;
use App\Domain\Assistant\Exception\AssistantUnavailableException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class AssistantService
{
    private const HISTORY_TTL_SECONDS = 1800;
    private const MAX_EXCHANGES = 5;

    public function __construct(
        private readonly AssistantResponderInterface $assistantClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly RateLimiterFactoryInterface $minuteLimiter,
        private readonly RateLimiterFactoryInterface $dayLimiter,
    ) {}

    public function reply(int $userId, AssistantRequest $request): AssistantResponse
    {
        $this->consumeLimit($this->minuteLimiter->create((string) $userId));
        $this->consumeLimit($this->dayLimiter->create((string) $userId));

        $cacheItem = $this->cache->getItem(sprintf('assistant.%d.%s', $userId, $request->conversationId));
        $history = $cacheItem->isHit() ? $cacheItem->get() : [];
        if (!is_array($history)) {
            throw new \UnexpectedValueException('Invalid assistant conversation history in cache.');
        }

        $reply = $this->assistantClient->reply($request->message, $history);
        $history[] = [$request->message, $reply];
        $history = array_slice($history, -self::MAX_EXCHANGES);
        $cacheItem->set($history)->expiresAfter(self::HISTORY_TTL_SECONDS);
        if (!$this->cache->save($cacheItem)) {
            throw new AssistantUnavailableException();
        }

        return new AssistantResponse($reply);
    }

    private function consumeLimit(\Symfony\Component\RateLimiter\LimiterInterface $limiter): void
    {
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter()->getTimestamp() - time();
            throw new TooManyRequestsHttpException(max(1, $retryAfter), 'Assistant usage limit exceeded. Try again later.');
        }
    }
}
