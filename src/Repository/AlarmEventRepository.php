<?php
namespace App\Repository;

use App\Entity\AlarmEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AlarmEvent>
 */
class AlarmEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AlarmEvent::class);
    }

    /** @return AlarmEvent[] newest first */
    public function findRecent(int $limit = 20): array
    {
        return $this->createQueryBuilder('a')
            ->orderBy('a.handledAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
