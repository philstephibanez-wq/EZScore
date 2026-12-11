<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Analysis\AnalysisJob;
use App\Domain\Analysis\AnalysisJobRepository;
use App\Domain\Analysis\AnalysisJobStatus;
use App\Domain\Song\Song;
use App\Domain\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gestion du cycle de vie des jobs d'analyse génériques : création en file
 * d'attente, prise en charge par un worker, mise à jour de la progression,
 * complétion ou échec.
 *
 * Dépendances clés : EntityManagerInterface, AnalysisJobRepository.
 */
final class AnalysisJobManager
{
    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     * @param AnalysisJobRepository $jobs Dépôt des jobs d'analyse.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalysisJobRepository $jobs,
    ) {
    }

    /**
     * Crée un job d'analyse en file d'attente (statut Queued).
     *
     * @param Song $song Morceau concerné.
     * @param User $createdBy Utilisateur demandeur.
     * @param string $kind Type d'analyse (ex. stems, chords, lyrics).
     * @param array $requestData Données de requête transmises au worker.
     * @return AnalysisJob
     */
    public function createQueued(Song $song, User $createdBy, string $kind, array $requestData): AnalysisJob
    {
        $job = new AnalysisJob($song, $createdBy, $kind, $requestData);
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * Prend en charge le prochain job en file (passage à Running, progression 0).
     *
     * @return AnalysisJob|null Null si aucun job n'est en attente.
     */
    public function claimNextQueued(): ?AnalysisJob
    {
        $job = $this->jobs->findNextQueued();
        if (!$job instanceof AnalysisJob) {
            return null;
        }

        $job->markRunning(0);
        $this->em->flush();

        return $job;
    }

    /**
     * Met à jour la progression d'un job en cours d'exécution.
     *
     * @param AnalysisJob $job Job concerné.
     * @param int $progress Pourcentage de progression.
     * @return AnalysisJob
     * @throws \DomainException Si le job n'est pas en cours d'exécution.
     */
    public function updateProgress(AnalysisJob $job, int $progress): AnalysisJob
    {
        if ($job->getStatus() !== AnalysisJobStatus::Running) {
            throw new \DomainException('Only a running analysis job can report progress.');
        }

        $job->setProgress($progress);
        $this->em->flush();

        return $job;
    }

    /**
     * Marque un job en cours comme terminé avec son résultat.
     *
     * @param AnalysisJob $job Job concerné.
     * @param array $resultData Résultat normalisé de l'analyse.
     * @return AnalysisJob
     * @throws \DomainException Si le job n'est pas en cours d'exécution.
     */
    public function complete(AnalysisJob $job, array $resultData): AnalysisJob
    {
        if ($job->getStatus() !== AnalysisJobStatus::Running) {
            throw new \DomainException('Only a running analysis job can be completed.');
        }

        $job->complete($resultData);
        $this->em->flush();

        return $job;
    }

    /**
     * Marque un job comme échoué avec un code d'erreur.
     *
     * @param AnalysisJob $job Job concerné.
     * @param string $errorCode Code d'erreur.
     * @return AnalysisJob
     * @throws \DomainException Si le job est déjà terminé ou annulé.
     */
    public function fail(AnalysisJob $job, string $errorCode): AnalysisJob
    {
        if (in_array($job->getStatus(), [
            AnalysisJobStatus::Completed,
            AnalysisJobStatus::Cancelled,
        ], true)) {
            throw new \DomainException('A completed or cancelled analysis job cannot be failed.');
        }

        $job->fail($errorCode);
        $this->em->flush();

        return $job;
    }
}
