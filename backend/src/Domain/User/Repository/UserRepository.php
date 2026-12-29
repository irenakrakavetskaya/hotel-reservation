<?php

declare(strict_types=1);

namespace App\Domain\User\Repository;

use App\Domain\User\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * @param string|null $role an assignable role, or ROLE_USER for accounts without any elevated role
     *
     * @return list<User>
     */
    public function search(?string $search, int $limit, int $offset, ?string $role = null): array
    {
        // Native SQL because DQL has no jsonb containment operator.
        $mapping = new ResultSetMappingBuilder($this->getEntityManager());
        $mapping->addRootEntityFromClassMetadata(User::class, 'u');

        $conditions = ['TRUE'];
        $parameters = ['limit' => $limit, 'offset' => $offset];
        if (null !== $search) {
            $conditions[] = 'u.email LIKE :search';
            $parameters['search'] = '%' . addcslashes(mb_strtolower($search), '%_\\') . '%';
        }
        if ('ROLE_USER' === $role) {
            // A plain account may be stored as [] or ["ROLE_USER"], so exclude elevated roles instead.
            foreach (User::ASSIGNABLE_ROLES as $index => $elevated) {
                $conditions[] = sprintf('NOT u.roles::jsonb @> CAST(:elevated%d AS jsonb)', $index);
                $parameters['elevated' . $index] = json_encode([$elevated], JSON_THROW_ON_ERROR);
            }
        } elseif (null !== $role) {
            $conditions[] = 'u.roles::jsonb @> CAST(:role AS jsonb)';
            $parameters['role'] = json_encode([$role], JSON_THROW_ON_ERROR);
        }

        $query = $this->getEntityManager()->createNativeQuery(
            sprintf(
                'SELECT %s FROM app_user u WHERE %s ORDER BY u.id LIMIT :limit OFFSET :offset',
                $mapping->generateSelectClause(),
                implode(' AND ', $conditions),
            ),
            $mapping,
        );
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        /** @var list<User> */
        return $query->getResult();
    }

    /** Counts admins while row-locking them, so concurrent demotions cannot both see "2 admins". */
    public function countAdminsForUpdate(): int
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT id FROM app_user WHERE roles::jsonb @> '[\"ROLE_ADMIN\"]'::jsonb FOR UPDATE",
        );

        return count($ids);
    }
}
