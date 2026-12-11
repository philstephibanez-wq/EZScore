<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Analysis\AnalysisJob;
use App\Domain\Analysis\AnalysisJobRepository;
use App\Domain\Analysis\AnalysisJobStatus;
use App\Domain\Song\Song;
use App\Domain\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cycle de vie des jobs de séparation en stems (kind « stems ») : mise en file
 * (avec option force), réclamation atomique par le worker, suivi du dernier
 * job / job actif, complétion et échec.
 *
 * Dépendances clés : EntityManagerInterface, AnalysisJobRepository,
 * Connection DBAL.
 */
final class SongStemJobService
{
    public const KIND = 'stems';

    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     * @param AnalysisJobRepository $jobs Dépôt des jobs d'analyse.
     * @param Connection $connection Connexion DBAL (réclamation atomique).
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalysisJobRepository $jobs,
        private readonly Connection $connection,
    ) {}

    /**
     * Met en file un job de séparation en stems (réutilise le job actif
     * existant).
     *
     * @param Song $song Morceau à traiter.
     * @param User $user Utilisateur demandeur.
     * @param bool $force Forcer une nouvelle séparation même si des stems existent.
     * @return AnalysisJob
     */
    public function queue(Song $song, User $user, bool $force): AnalysisJob
    {
        $active = $this->findActive($song);
        if ($active instanceof AnalysisJob) {
            return $active;
        }

        $job = new AnalysisJob($song, $user, self::KIND, [
            'force' => $force,
            'audio_sha256' => $song->getAudioSha256(),
            'scope' => 'stems_only',
        ]);

        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * Réclame atomiquement le plus ancien job de stems en file (passage à
     * Running) ; 3 tentatives en cas de contention.
     *
     * @return AnalysisJob|null Null si aucun job n'est en attente.
     */
    public function claimNext(): ?AnalysisJob
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $id = $this->connection->fetchOne(
                'SELECT id
                 FROM analysis_jobs
                 WHERE kind = :kind AND status = :status
                 ORDER BY created_at ASC, id ASC
                 LIMIT 1',
                [
                    'kind' => self::KIND,
                    'status' => AnalysisJobStatus::Queued->value,
                ],
            );

            if ($id === false) {
                return null;
            }

            $updated = $this->connection->executeStatement(
                'UPDATE analysis_jobs
                 SET status = :running,
                     progress = 1,
                     updated_at = :updated
                 WHERE id = :id AND status = :queued',
                [
                    'running' => AnalysisJobStatus::Running->value,
                    'updated' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                    'id' => (int) $id,
                    'queued' => AnalysisJobStatus::Queued->value,
                ],
            );

            if ($updated !== 1) {
                continue;
            }

            $this->em->clear();

            $job = $this->jobs->find((int) $id);

            return $job instanceof AnalysisJob ? $job : null;
        }

        return null;
    }

    /**
     * Retourne le dernier job de stems créé pour le morceau.
     *
     * @param Song $song Morceau concerné.
     * @return AnalysisJob|null
     */
    public function latest(Song $song): ?AnalysisJob
    {
        return $this->jobs->createQueryBuilder('job')
            ->andWhere('job.song = :song')
            ->andWhere('job.kind = :kind')
            ->setParameter('song', $song)
            ->setParameter('kind', self::KIND)
            ->orderBy('job.createdAt', 'DESC')
            ->addOrderBy('job.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retourne le job de stems actif (en file ou en cours) du morceau.
     *
     * @param Song $song Morceau concerné.
     * @return AnalysisJob|null
     */
    public function findActive(Song $song): ?AnalysisJob
    {
        return $this->jobs->createQueryBuilder('job')
            ->andWhere('job.song = :song')
            ->andWhere('job.kind = :kind')
            ->andWhere('job.status IN (:statuses)')
            ->setParameter('song', $song)
            ->setParameter('kind', self::KIND)
            ->setParameter('statuses', [
                AnalysisJobStatus::Queued->value,
                AnalysisJobStatus::Running->value,
            ])
            ->orderBy('job.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param array<string,mixed> $result
     */
    public function complete(AnalysisJob $job, array $result): void
    {
        $job->complete($result);
        $this->em->flush();
    }

    /**
     * Marque le job de stems comme échoué (code tronqué à 80 caractères).
     *
     * @param AnalysisJob $job Job concerné.
     * @param string $error Message d'erreur.
     * @return void
     */
    public function fail(AnalysisJob $job, string $error): void
    {
        $code = trim($error) !== '' ? mb_substr(trim($error), 0, 80) : 'stems_failed';
        $job->fail($code);
        $this->em->flush();
    }
}
