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
 * Cycle de vie des jobs d'analyse de paroles (kind « lyrics », modes
 * « align » / « extract ») : mise en file (avec écriture du fichier de
 * paroles pour l'alignement), réclamation atomique par le worker, suivi du
 * dernier job / job actif, complétion et échec.
 *
 * Dépendances clés : EntityManagerInterface, AnalysisJobRepository,
 * Connection DBAL, LyricsTimelineStorage.
 */
final class SongLyricsJobService
{
    public const KIND = 'lyrics';

    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     * @param AnalysisJobRepository $jobs Dépôt des jobs d'analyse.
     * @param Connection $connection Connexion DBAL (réclamation atomique).
     * @param LyricsTimelineStorage $storage Stockage des artefacts LyricsLab.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalysisJobRepository $jobs,
        private readonly Connection $connection,
        private readonly LyricsTimelineStorage $storage,
    ) {}

    /**
     * Met en file un job d'analyse de paroles (réutilise le job actif de même
     * mode).
     *
     * @param Song $song Morceau à analyser.
     * @param User $user Utilisateur demandeur.
     * @param string $mode Mode d'analyse : « align » (alignement sur un texte
     *                    fourni) ou « extract » (extraction seule).
     * @return AnalysisJob
     * @throws \InvalidArgumentException Si le mode est invalide.
     * @throws \DomainException Si un job actif d'un autre mode existe
     *                           (lyrics_job_mode_conflict) ou si le mode « align »
     *                           est demandé sans texte de paroles (lyrics_text_required).
     */
    public function queue(Song $song, User $user, string $mode = 'align'): AnalysisJob
    {
        if (!in_array($mode, ['align', 'extract'], true)) {
            throw new \InvalidArgumentException('Invalid lyrics job mode.');
        }

        if ($active = $this->findActive($song)) {
            $activeMode = (string) ($active->getRequestData()['mode'] ?? 'align');
            if ($activeMode === $mode) {
                return $active;
            }

            throw new \DomainException('lyrics_job_mode_conflict:'.$activeMode);
        }

        $request = [
            'audio_sha256' => $song->getAudioSha256(),
            'scope' => 'lyrics',
            'mode' => $mode,
            'language' => 'auto',
        ];

        if ($mode === 'align') {
            $lyrics = trim((string) $song->getLyricsSourceText());
            if ($lyrics === '') {
                throw new \DomainException('lyrics_text_required');
            }
            $request['lyrics_file'] = $this->storage->writeLyrics($song, $lyrics);
        }

        $job = new AnalysisJob($song, $user, self::KIND, $request);
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * Réclame atomiquement le plus ancien job de paroles en file (passage à
     * Running) ; 3 tentatives en cas de contention.
     *
     * @return AnalysisJob|null Null si aucun job n'est en attente.
     */
    public function claimNext(): ?AnalysisJob
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $id = $this->connection->fetchOne(
                'SELECT id FROM analysis_jobs WHERE kind=:kind AND status=:status ORDER BY created_at ASC,id ASC LIMIT 1',
                ['kind' => self::KIND, 'status' => AnalysisJobStatus::Queued->value],
            );
            if ($id === false) {
                return null;
            }

            $updated = $this->connection->executeStatement(
                'UPDATE analysis_jobs SET status=:running, progress=1, updated_at=:updated WHERE id=:id AND status=:queued',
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
     * Retourne le dernier job de paroles créé pour le morceau.
     *
     * @param Song $song Morceau concerné.
     * @return AnalysisJob|null
     */
    public function latest(Song $song): ?AnalysisJob
    {
        return $this->jobs->createQueryBuilder('job')
            ->andWhere('job.song=:song')
            ->andWhere('job.kind=:kind')
            ->setParameter('song', $song)
            ->setParameter('kind', self::KIND)
            ->orderBy('job.createdAt', 'DESC')
            ->addOrderBy('job.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retourne le job de paroles actif (en file ou en cours) du morceau.
     *
     * @param Song $song Morceau concerné.
     * @return AnalysisJob|null
     */
    public function findActive(Song $song): ?AnalysisJob
    {
        return $this->jobs->createQueryBuilder('job')
            ->andWhere('job.song=:song')
            ->andWhere('job.kind=:kind')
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
     * Marque le job de paroles comme terminé avec son résultat.
     *
     * @param AnalysisJob $job Job concerné.
     * @param array $result Résultat de l'analyse.
     * @return void
     */
    public function complete(AnalysisJob $job, array $result): void
    {
        $job->complete($result);
        $this->em->flush();
    }

    /**
     * Marque le job de paroles comme échoué (code tronqué à 80 caractères).
     *
     * @param AnalysisJob $job Job concerné.
     * @param string $error Message d'erreur.
     * @return void
     */
    public function fail(AnalysisJob $job, string $error): void
    {
        $job->fail(trim($error) !== '' ? mb_substr(trim($error), 0, 80) : 'lyrics_failed');
        $this->em->flush();
    }
}
