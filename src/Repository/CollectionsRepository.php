<?php

namespace App\Repository;

use App\Entity\CollectionItem;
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
     * Loads what every card and row of a list shows, the number of items, the cover and the owner, in two queries for the whole list;
     * otherwise each collection asks for its own.
     *
     * @param Collections[] $collections
     */
    public function preload(array $collections): void
    {
        if (!$collections) {
            return;
        }
        // the result is not needed: the query fills in the owners and covers of the collections already loaded
        $this->createQueryBuilder('c')
            ->addSelect('owner', 'cover', 'item')
            ->join('c.owner', 'owner')
            ->leftJoin('c.coverEntry', 'cover')
            ->leftJoin('cover.item', 'item')
            ->andWhere('c IN (:collections)')
            ->setParameter('collections', $collections)
            ->getQuery()
            ->getResult();

        $counts = array_column($this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(e.collection) AS id', 'COUNT(e.id) AS total')
            ->from(CollectionItem::class, 'e')
            ->andWhere('e.collection IN (:collections)')
            ->setParameter('collections', $collections)
            ->groupBy('e.collection')
            ->getQuery()
            ->getArrayResult(), 'total', 'id');
        foreach ($collections as $collection) {
            $collection->setEntryCount((int) ($counts[$collection->getId()] ?? 0));
        }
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
