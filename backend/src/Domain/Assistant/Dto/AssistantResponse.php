<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Dto;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['reply'])]
final class AssistantResponse
{
    public function __construct(
        #[OA\Property(type: 'string')]
        public readonly string $reply,
    ) {}
}
