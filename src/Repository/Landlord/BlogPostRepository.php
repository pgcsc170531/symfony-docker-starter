<?php

namespace App\Repository\Landlord;

use App\Entity\Landlord\BlogPost;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BlogPost>
 */
class BlogPostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BlogPost::class);
    }

    /**
     * Admin listing: every post, newest first, with an optional free-text
     * search over title / slug / keyword and a status filter.
     *
     * @return list<BlogPost>
     */
    public function forAdmin(?string $q, ?string $status): array
    {
        $qb = $this->createQueryBuilder('p')
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.createdAt', 'DESC');

        $this->applyStatus($qb, $status);

        if ($q !== null && trim($q) !== '') {
            $term = '%' . mb_strtolower(trim($q)) . '%';
            $qb->andWhere(
                'LOWER(p.title) LIKE :q OR LOWER(p.slug) LIKE :q OR LOWER(p.primaryKeyword) LIKE :q'
            )->setParameter('q', $term);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Public index: one page of published posts, newest first.
     *
     * @return list<BlogPost>
     */
    public function publishedPage(int $limit, int $offset): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.status = :status')
            ->andWhere('p.publishedAt IS NOT NULL')
            ->setParameter('status', BlogPost::STATUS_PUBLISHED)
            ->orderBy('p.publishedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
    }

    public function countPublished(): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.status = :status')
            ->andWhere('p.publishedAt IS NOT NULL')
            ->setParameter('status', BlogPost::STATUS_PUBLISHED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findOnePublishedBySlug(string $slug): ?BlogPost
    {
        return $this->createQueryBuilder('p')
            ->where('p.slug = :slug')
            ->andWhere('p.status = :status')
            ->setParameter('slug', $slug)
            ->setParameter('status', BlogPost::STATUS_PUBLISHED)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Bump the counter without loading and flushing the entity.
     *
     * A raw UPDATE keeps this to one statement and is atomic under concurrent
     * reads — two visitors at the same second cannot overwrite each other the
     * way a read-modify-write through the ORM can.
     */
    public function incrementViews(int $id): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE blog_post SET view_count = view_count + 1, last_viewed_at = ? WHERE id = ?',
            [new \DateTimeImmutable(), $id],
            [\Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE, \Doctrine\DBAL\Types\Types::INTEGER],
        );
    }

    public function totalViews(): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COALESCE(SUM(p.viewCount), 0)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<BlogPost>
     */
    public function mostViewed(int $limit = 5): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.status = :status')
            ->setParameter('status', BlogPost::STATUS_PUBLISHED)
            ->orderBy('p.viewCount', 'DESC')
            ->addOrderBy('p.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countByStatus(string $status): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.status = :status')
            ->setParameter('status', $status)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<BlogPost> */
    public function recentForApi(int $limit = 50): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<BlogPost> */
    public function allPublishedForSitemap(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.status = :status')
            ->andWhere('p.publishedAt IS NOT NULL')
            ->setParameter('status', BlogPost::STATUS_PUBLISHED)
            ->orderBy('p.publishedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** True when another post already owns this slug. */
    public function slugTaken(string $slug, ?int $exceptId = null): bool
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.slug = :slug')
            ->setParameter('slug', $slug);

        if ($exceptId !== null) {
            $qb->andWhere('p.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    private function applyStatus(QueryBuilder $qb, ?string $status): void
    {
        if ($status === BlogPost::STATUS_PUBLISHED || $status === BlogPost::STATUS_DRAFT) {
            $qb->andWhere('p.status = :status')->setParameter('status', $status);
        }
    }
}
