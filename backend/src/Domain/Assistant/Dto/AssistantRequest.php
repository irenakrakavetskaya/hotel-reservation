<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['conversationId', 'message'])]
final class AssistantRequest
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    #[OA\Property(type: 'string', format: 'uuid')]
    public string $conversationId = '';

    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 1000)]
    #[OA\Property(type: 'string', minLength: 1, maxLength: 1000)]
    public string $message = '';
}
