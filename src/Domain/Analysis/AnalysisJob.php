<?php

declare(strict_types=1);

namespace App\Domain\Analysis;

use App\Domain\Song\Song;
use App\Domain\User\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AnalysisJobRepository::class)]
#[ORM\Table(name: 'analysis_jobs')]
/**
 * Tâche d'analyse audio d'un morceau (tempo, accords, battements...) exécutée en arrière-plan.
 *
 * Table associée : analysis_jobs.
 * Relations : ManyToOne vers Song (onDelete CASCADE) et vers l'utilisateur créateur (onDelete RESTRICT).
 * Cycle de vie piloté par AnalysisJobStatus : queued, running, completed, failed, cancelled.
 */
class AnalysisJob
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

/** Morceau analysé (clé étrangère song_id, suppression en cascade). */
    #[ORM\ManyToOne(targetEntity: Song::class)]
    #[ORM\JoinColumn(name: 'song_id', nullable: false, onDelete: 'CASCADE')]
    private Song $song;

/** Utilisateur ayant demandé l'analyse (created_by, onDelete RESTRICT). */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column(length: 40)]
/** Nature de l'analyse demandée (ex. détection de tempo, d'accords). */
    private string $kind = '';

    #[ORM\Column(length: 16, enumType: AnalysisJobStatus::class)]
/** État courant de la tâche dans la file d'attente. */
    private AnalysisJobStatus $status = AnalysisJobStatus::Queued;

    #[ORM\Column]
/** Avancement en pourcentage, borné entre 0 et 100. */
    private int $progress = 0;

    #[ORM\Column(type: 'json')]
/** Paramètres d'entrée de l'analyse, sérialisés en JSON. */
    private array $requestData = [];

    #[ORM\Column(type: 'json', nullable: true)]
/** Résultat de l'analyse une fois la tâche terminée, en JSON. */
    private ?array $resultData = null;

    #[ORM\Column(length: 80, nullable: true)]
/** Code d'erreur métier renseigné en cas d'échec. */
    private ?string $errorCode = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * Crée une tâche en file d'attente (queued, progression 0).
     * @throws \InvalidArgumentException si le type d'analyse (kind) est vide.
     */
    public function __construct(Song $song, User $createdBy, string $kind, array $requestData)
    {
        $kind = trim($kind);
        if ($kind === '') {
            throw new \InvalidArgumentException('Analysis job kind is required.');
        }

        $this->song = $song;
        $this->createdBy = $createdBy;
        $this->kind = $kind;
        $this->requestData = $requestData;
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int { return $this->id; }
    public function getSong(): Song { return $this->song; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function getKind(): string { return $this->kind; }
    public function getStatus(): AnalysisJobStatus { return $this->status; }
    public function getProgress(): int { return $this->progress; }
    public function getRequestData(): array { return $this->requestData; }
    public function getResultData(): ?array { return $this->resultData; }
    public function getErrorCode(): ?string { return $this->errorCode; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** Passe la tâche à l'état running avec la progression donnée. */
    public function markRunning(int $progress = 0): self
    {
        $this->status = AnalysisJobStatus::Running;
        return $this->setProgress($progress);
    }

    /**
     * Met à jour l'avancement et la date de modification.
     * @throws \InvalidArgumentException si la progression sort de l'intervalle 0-100.
     */
    public function setProgress(int $progress): self
    {
        if ($progress < 0 || $progress > 100) {
            throw new \InvalidArgumentException('Analysis progress must be between 0 and 100.');
        }
        $this->progress = $progress;
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    /** Termine la tâche avec succès : status completed, progression 100, résultat stocké. */
    public function complete(array $resultData): self
    {
        $this->status = AnalysisJobStatus::Completed;
        $this->progress = 100;
        $this->resultData = $resultData;
        $this->errorCode = null;
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    /**
     * Marque la tâche comme échouée avec un code d'erreur.
     * @throws \InvalidArgumentException si le code d'erreur est vide.
     */
    public function fail(string $errorCode): self
    {
        $errorCode = trim($errorCode);
        if ($errorCode === '') {
            throw new \InvalidArgumentException('Analysis error code is required.');
        }
        $this->status = AnalysisJobStatus::Failed;
        $this->errorCode = $errorCode;
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    /** Renouvelle le bail (updatedAt) pour signaler que la tâche est toujours vivante. */
    public function touchLease(): self
    {
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    /** Remet la tâche en file d'attente (queued, progression 0, erreur effacée). */
    public function requeue(): self
    {
        $this->status = AnalysisJobStatus::Queued;
        $this->progress = 0;
        $this->errorCode = null;
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    /** Annule la tâche (status cancelled). */
    public function cancel(): self
    {
        $this->status = AnalysisJobStatus::Cancelled;
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }
}
