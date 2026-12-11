<?php
namespace App\Repository;

use App\Entity\SongRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SongRequest>
 */
class SongRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SongRequest::class);
    }

    /** @return SongRequest[] */
    public function findPending(): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.status = :status')
            ->setParameter('status', SongRequest::STATUS_PENDING)
            ->orderBy('r.requestedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Requests stay in the table as history (for suggestions), so an approval that never got
     * played is only picked up for a day, as when old requests were still deleted.
     */
    public function findNextApproved(): ?SongRequest
    {
        return $this->createQueryBuilder('r')
            ->where('r.status = :status')
            ->andWhere('r.approvedAt >= :since')
            ->setParameter('status', SongRequest::STATUS_APPROVED)
            ->setParameter('since', new \DateTimeImmutable('-1 day'))
            ->orderBy('r.approvedAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Requests made since $since, newest first; optionally only those of one requester.
     *
     * @return SongRequest[]
     */
    public function findRecentSince(\DateTimeImmutable $since, ?string $requestedBy = null, int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('r')
            ->where('r.requestedAt >= :since')
            ->setParameter('since', $since)
            ->orderBy('r.requestedAt', 'DESC')
            ->setMaxResults($limit);

        if ($requestedBy !== null) {
            $qb->andWhere('r.requestedBy = :requestedBy')->setParameter('requestedBy', $requestedBy);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Everything one person has requested, newest first: the basis for their song suggestions.
     *
     * @return SongRequest[]
     */
    public function findHistoryFor(string $requestedBy, int $limit = 30): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.requestedBy = :requestedBy')
            ->setParameter('requestedBy', $requestedBy)
            ->orderBy('r.requestedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
