<?php

namespace App\Repository\Tenant;

use App\Entity\Tenant\StudentDiscount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Scholarship/discount awards — read side.
 *
 * Every screen that lists awards needs the pupil, the guardian and the rule for
 * each row. Letting Doctrine lazy-load those three relations turns a board of
 * 300 awards into 900 queries, which on a school's connection is a screen that
 * times out before it paints.
 *
 * @extends ServiceEntityRepository<StudentDiscount>
 */
class StudentDiscountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StudentDiscount::class);
    }

    /**
     * Every award, with pupil, guardian and rule already hydrated.
     *
     * @return StudentDiscount[]
     */
    public function findAllDetailed(): array
    {
        return $this->createQueryBuilder('sd')
            ->addSelect('s', 'r', 'g')
            ->join('sd.student', 's')
            ->join('sd.discountType', 'r')
            ->leftJoin('s.guardian', 'g')
            ->orderBy('s.firstName', 'ASC')
            ->addOrderBy('s.lastName', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
