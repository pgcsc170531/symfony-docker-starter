<?php

namespace App\Repository\Landlord;

use App\Entity\Landlord\ApiKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiKey>
 */
class ApiKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiKey::class);
    }

    /** Lookup is by hash — the raw key is never stored, so it can never be searched for. */
    public function findActiveByHash(string $hash): ?ApiKey
    {
        return $this->findOneBy(['keyHash' => $hash, 'isActive' => true]);
    }

    /** @return list<ApiKey> */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('k')
            ->orderBy('k.isActive', 'DESC')
            ->addOrderBy('k.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
