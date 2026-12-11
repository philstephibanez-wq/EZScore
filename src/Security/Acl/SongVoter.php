<?php

declare(strict_types=1);

namespace App\Security\Acl;

use App\Domain\Song\Song;
use App\Domain\Song\SongStatus;
use App\Domain\User\User;
use App\Service\SongAccessPolicy;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter d'autorisation centralisé sur les morceaux (Song).
 *
 * Rôle dans la chaîne de sécurité : point unique de décision des privilèges
 * SONG_VIEW, SONG_EDIT, SONG_PUBLISH et SONG_REPLACE_AUDIO, afin de ne pas
 * disperser les règles de visibilité des morceaux dans le code des playlists
 * et des groupes. Un morceau publié est visible par tous ; sinon, seuls les
 * éditeurs (ROLE_EDITOR) ayant accès en édition au morceau (via
 * SongAccessPolicy) sont autorisés. L'administrateur (ROLE_ADMIN) est
 * toujours accepté.
 */
final class SongVoter extends Voter
{
    private const SUPPORTED = [
        AclPrivilege::SONG_VIEW,
        AclPrivilege::SONG_EDIT,
        AclPrivilege::SONG_PUBLISH,
        AclPrivilege::SONG_REPLACE_AUDIO,
    ];

    /**
     * Constructeur du voter.
     *
     * @param AccessDecisionManagerInterface $accessDecisionManager Décideur d'accès (vérification ROLE_ADMIN / ROLE_EDITOR)
     * @param SongAccessPolicy               $songAccess            Politique d'accès aux morceaux (canEdit)
     */
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly SongAccessPolicy $songAccess,
    ) {
    }

    /**
     * Accepte les privilèges SONG_* appliqués à une entité Song.
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Song && in_array($attribute, self::SUPPORTED, true);
    }

    /**
     * Évalue le privilège demandé sur le morceau : un morceau publié est
     * visible par tous, sinon le privilège est accordé aux éditeurs ayant
     * accès en édition au morceau.
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        if (!$subject instanceof Song) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        $user = $token->getUser();

        if ($attribute === AclPrivilege::SONG_VIEW && $subject->getStatus() === SongStatus::Published) {
            return true;
        }

        if (!$user instanceof User || !$this->accessDecisionManager->decide($token, ['ROLE_EDITOR'])) {
            return false;
        }

        $ownsSong = $this->songAccess->canEdit($subject,$user,false);

        return match ($attribute) {
            AclPrivilege::SONG_VIEW,
            AclPrivilege::SONG_EDIT,
            AclPrivilege::SONG_PUBLISH,
            AclPrivilege::SONG_REPLACE_AUDIO => $ownsSong,
            default => false,
        };
    }
}
