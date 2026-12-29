<?php

declare(strict_types=1);

namespace App\Domain\User\Controller;

use App\Domain\User\Dto\UpdateUserRolesRequest;
use App\Domain\User\Dto\UserResponse;
use App\Domain\User\Entity\User;
use App\Domain\User\Security\UserManagementVoter;
use App\Domain\User\Service\UserRoleService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/v1/admin/users')]
#[IsGranted(UserManagementVoter::MANAGE)]
#[OA\Tag(name: 'Users')]
#[OA\Response(response: 401, description: 'Authentication required')]
#[OA\Response(response: 403, description: 'Admin access required')]
final class UserAdminController extends AbstractController
{
    private const MAX_PAGE_SIZE = 100;

    public function __construct(private readonly UserRoleService $roles) {}

    #[Route('', name: 'admin_user_list', methods: ['GET'])]
    #[OA\Get(security: [['Bearer' => []]])]
    #[OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', default: 50))]
    #[OA\Parameter(name: 'offset', in: 'query', schema: new OA\Schema(type: 'integer', default: 0))]
    #[OA\Parameter(name: 'role', in: 'query', description: 'Only accounts holding this role; ROLE_USER means no elevated role', schema: new OA\Schema(type: 'string', enum: ['ROLE_USER', ...User::ASSIGNABLE_ROLES]))]
    #[OA\Response(response: 200, description: 'Users; admin only', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: UserResponse::class))))]
    #[OA\Response(response: 422, description: 'Unknown role filter')]
    public function list(Request $request): JsonResponse
    {
        $search = $request->query->get('search');
        $role = $request->query->getString('role') ?: null;
        if (null !== $role && !in_array($role, ['ROLE_USER', ...User::ASSIGNABLE_ROLES], true)) {
            throw new UnprocessableEntityHttpException('Unknown role filter.');
        }
        $limit = max(1, min(self::MAX_PAGE_SIZE, $request->query->getInt('limit', 50)));
        $offset = max(0, $request->query->getInt('offset', 0));

        $users = $this->roles->list(is_string($search) && '' !== trim($search) ? trim($search) : null, $limit, $offset, $role);

        return $this->json(array_map(UserResponse::fromEntity(...), $users));
    }

    #[Route('/{id<\d+>}/roles', name: 'admin_user_roles', methods: ['PUT'])]
    #[OA\Put(security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'Updated user; admin only', content: new Model(type: UserResponse::class))]
    #[OA\Response(response: 404, description: 'User not found', content: new OA\JsonContent(ref: '#/components/schemas/DomainError'))]
    #[OA\Response(response: 409, description: 'Role change disallowed', content: new OA\JsonContent(ref: '#/components/schemas/DomainError'))]
    #[OA\Response(response: 422, description: 'Invalid request; JSON problem details when requested', content: new OA\JsonContent(ref: '#/components/schemas/HttpProblem'))]
    public function updateRoles(int $id, #[MapRequestPayload] UpdateUserRolesRequest $payload, #[CurrentUser] User $actor): JsonResponse
    {
        return $this->json(UserResponse::fromEntity($this->roles->updateRoles($id, $payload->roles, $actor)));
    }
}
