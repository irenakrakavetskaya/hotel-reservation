<?php

declare(strict_types=1);

namespace App\Domain\System\Controller;

use App\Domain\System\Service\ReadinessRunner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class ReadinessController
{
    public function __construct(private readonly ReadinessRunner $runner) {}

    #[Route('/internal/health', name: 'internal_health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $ready = $this->runner->isReady();

        return new JsonResponse(
            ['status' => $ready ? 'ready' : 'unavailable'],
            $ready ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }
}
