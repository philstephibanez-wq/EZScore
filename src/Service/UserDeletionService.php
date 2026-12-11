<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Analysis\AnalysisJob;
use App\Domain\Playlist\Playlist;
use App\Domain\User\User;
use App\Domain\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suppression d'un compte utilisateur par un administrateur, avec protections
 * (pas soi-même, pas le dernier admin actif, pas d'historique d'analyse) :
 * les playlists personnelles sont supprimées, les autres playlists sont
 * réassignées à l'administrateur, puis l'utilisateur est supprimé.
 *
 * Dépendances clés : EntityManagerInterface, UserRepository.
 */
final class UserDeletionService
{
    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     * @param UserRepository $users Dépôt des utilisateurs.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Supprime le compte cible après vérifications et réassignations.
     *
     * @param User $target Utilisateur à supprimer.
     * @param User $actor Administrateur réalisant la suppression.
     * @return void
     * @throws \LogicException Si l'un des utilisateurs n'est pas persisté.
     * @throws \DomainException Si la cible est l'acteur lui-même
     *                          (users.error.delete_self), le dernier admin actif
     *                          (users.error.delete_last_admin) ou possède un
     *                          historique d'analyse (users.error.delete_analysis_history).
     */
    public function delete(User $target, User $actor): void
    {
        if ($target->getId() === null || $actor->getId() === null) {
            throw new \LogicException('Persisted users are required.');
        }

        if ($target->getId() === $actor->getId()) {
            throw new \DomainException('users.error.delete_self');
        }

        if (
            $target->isActive()
            && $target->getPrimaryRole() === 'ROLE_ADMIN'
            && $this->users->countActiveAdmins() <= 1
        ) {
            throw new \DomainException('users.error.delete_last_admin');
        }

        $analysisJobCount = $this->em
            ->getRepository(AnalysisJob::class)
            ->count(['createdBy' => $target]);

        if ($analysisJobCount > 0) {
            throw new \DomainException('users.error.delete_analysis_history');
        }

        /*
         * Personal playlists owned by the deleted account are removed.
         * Other playlists created by that account (for example group playlists)
         * are preserved and their technical creator is transferred to the admin
         * performing the deletion.
         */
        $playlists = $this->em
            ->getRepository(Playlist::class)
            ->findBy(['createdBy' => $target]);

        foreach ($playlists as $playlist) {
            if (
                $playlist->getOwnerType() === 'user'
                && $playlist->getOwnerId() === $target->getId()
            ) {
                $this->em->remove($playlist);
                continue;
            }

            $playlist->setCreatedBy($actor);
        }

        /*
         * Existing DB constraints then apply:
         * - group memberships: CASCADE
         * - songs.editor_id: SET NULL
         * - remaining playlists: already reassigned above
         * - analysis_jobs.created_by: protected above (RESTRICT)
         */
        $this->em->remove($target);
        $this->em->flush();
    }
}
