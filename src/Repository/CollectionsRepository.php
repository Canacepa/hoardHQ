<?php

namespace App\Repository;

use App\Entity\Collections;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Collections>
 */
class CollectionsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Collections::class);
    }

    /**
     * Most recently updated public collections owned by any of $owners.
     *
     * @param User[]|iterable $owners
     * @return Collections[]
     */
    public function latestPublicOf(iterable $owners, int $limit): array
    {
        $owners = [...$owners];
        if (!$owners) {
            return [];
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.public = true')
            ->andWhere('c.owner IN (:owners)')
            ->setParameter('owners', $owners)
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
