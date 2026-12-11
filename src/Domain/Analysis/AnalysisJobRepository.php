<?php

declare(strict_types=1);

namespace App\Domain\Analysis;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository Doctrine des AnalysisJob (table analysis_jobs).
 * Alimente la file de traitement du worker d'analyse (desktop/headless).
 */
final class AnalysisJobRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnalysisJob::class);
    }

    /** @return list<AnalysisJob> */
    /**
     * Retourne les tâches visibles par le bureau : queued et running,
     * les running en premier puis les plus anciennes.
     * @return list<AnalysisJob>
     */
    public function findDesktopQueue(int $limit = 100): array
    {
        return $this->createQueryBuilder('job')
            ->leftJoin('job.song', 'song')
            ->addSelect('song')
            ->andWhere('job.status IN (:statuses)')
            ->setParameter('statuses', [
                AnalysisJobStatus::Queued->value,
                AnalysisJobStatus::Running->value,
            ])
            ->orderBy('job.status', 'DESC')
            ->addOrderBy('job.createdAt', 'ASC')
            ->addOrderBy('job.id', 'ASC')
            ->setMaxResults(max(1, min(500, $limit)))
            ->getQuery()
            ->getResult();
    }

    /**
     * Retourne les tâches running dont le bail (updatedAt) est périmé avant $cutoff.
     * @return list<AnalysisJob>
     */
    public function findStaleRunning(\DateTimeImmutable $cutoff): array
    {
        return $this->createQueryBuilder('job')->andWhere('job.status = :status')->andWhere('job.updatedAt < :cutoff')->setParameter('status', AnalysisJobStatus::Running->value)->setParameter('cutoff',$cutoff)->orderBy('job.updatedAt','ASC')->getQuery()->getResult();
    }

    /** Retourne la plus ancienne tâche en attente, ou null si la file est vide. */
    public function findNextQueued(): ?AnalysisJob
    {
        return $this->createQueryBuilder('job')
            ->andWhere('job.status = :status')
            ->setParameter('status', AnalysisJobStatus::Queued->value)
            ->orderBy('job.createdAt', 'ASC')
            ->addOrderBy('job.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
