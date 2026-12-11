<?php
declare(strict_types=1);
namespace App\Service;
use App\Domain\Song\Song;
use App\Domain\Song\SongCollaboratorRepository;
use App\Domain\User\User;
/**
 * Politique d'accès aux morceaux : propriétaire (éditeur du morceau),
 * droit d'édition (admin, propriétaire ou collaborateur) et gestion des
 * délégations (admin ou propriétaire uniquement).
 *
 * Dépendances clés : SongCollaboratorRepository.
 */
final class SongAccessPolicy {
    /**
     * @param SongCollaboratorRepository $collaborators Dépôt des collaborateurs.
     */
    public function __construct(private readonly SongCollaboratorRepository $collaborators){}
    /**
     * Indique si l'utilisateur est le propriétaire (éditeur) du morceau.
     *
     * @param Song $song Morceau concerné.
     * @param User $user Utilisateur testé.
     * @return bool
     */
    public function isOwner(Song $song,User $user):bool{return $song->getEditor()?->getId()===$user->getId();}
    /**
     * Indique si l'utilisateur peut éditer le morceau (admin, propriétaire ou
     * collaborateur).
     *
     * @param Song $song Morceau concerné.
     * @param User $user Utilisateur testé.
     * @param bool $isAdmin L'utilisateur a-t-il le rôle admin.
     * @return bool
     */
    public function canEdit(Song $song,User $user,bool $isAdmin):bool{return $isAdmin||$this->isOwner($song,$user)||$this->collaborators->isCollaborator($song,$user);}
    /**
     * Indique si l'utilisateur peut gérer les délégations du morceau (admin ou
     * propriétaire uniquement).
     *
     * @param Song $song Morceau concerné.
     * @param User $user Utilisateur testé.
     * @param bool $isAdmin L'utilisateur a-t-il le rôle admin.
     * @return bool
     */
    public function canManageDelegation(Song $song,User $user,bool $isAdmin):bool{return $isAdmin||$this->isOwner($song,$user);}
}
