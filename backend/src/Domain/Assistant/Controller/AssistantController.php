<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Controller;

use App\Domain\Assistant\Dto\AssistantRequest;
use App\Domain\Assistant\Dto\AssistantResponse;
use App\Domain\Assistant\Service\AssistantService;
use App\Domain\User\Security\AppUserInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/v1/assistant')]
#[IsGranted('ROLE_USER')]
#[OA\Tag(name: 'Assistant')]
#[OA\Response(response: 401, description: 'Authentication required')]
#[OA\Response(response: 403, description: 'Access denied')]
final class AssistantController extends AbstractController
{
    public function __construct(private readonly AssistantService $assistant) {}

    #[Route('', name: 'assistant_reply', methods: ['POST'])]
    #[OA\Post(security: [['Bearer' => []]])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['conversationId', 'message'],
        properties: [
            new OA\Property(property: 'conversationId', type: 'string', format: 'uuid'),
            new OA\Property(property: 'message', type: 'string', minLength: 1, maxLength: 1000),
        ],
    ))]
    #[OA\Response(response: 200, description: 'Assistant reply', content: new Model(type: AssistantResponse::class))]
    #[OA\Response(response: 422, description: 'Invalid request; JSON problem details when requested', content: new OA\JsonContent(ref: '#/components/schemas/HttpProblem'))]
    #[OA\Response(response: 429, description: 'Per-user assistant usage limit exceeded', headers: [new OA\Header(header: 'Retry-After', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 503, description: 'Assistant service unavailable', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string')]))]
    public function reply(
        #[MapRequestPayload]
        AssistantRequest $request,
        #[CurrentUser]
        AppUserInterface $user,
    ): JsonResponse {
        return $this->json($this->assistant->reply($user->getId(), $request));
    }
}
