<?php
declare(strict_types=1);

namespace App\Service;

use App\Domain\Song\LyricsSourceRevision;
use App\Domain\Song\LyricsSourceRevisionRepository;
use App\Domain\Song\Song;
use App\Domain\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Historique des versions du texte source des paroles d'un morceau
 * (LyricsSourceRevision) : sauvegarde, archivage, restauration et suppression,
 * avec normalisation du contenu (fins de ligne) et des métadonnées.
 *
 * Dépendances clés : LyricsSourceRevisionRepository, EntityManagerInterface.
 */
final class LyricsSourceHistoryService
{
    public const SOURCES = ['manual', 'lyrics_ovh', 'whisper', 'other', 'restore', 'legacy'];

    /**
     * @param LyricsSourceRevisionRepository $revisions Dépôt des révisions.
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     */
    public function __construct(
        private readonly LyricsSourceRevisionRepository $revisions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Enregistre une version du texte source des paroles (réutilise la dernière
     * révision si le contenu est identique) et met à jour le morceau.
     *
     * @param Song $song Morceau concerné.
     * @param string $content Nouveau texte des paroles.
     * @param User $user Auteur de la modification.
     * @param string $sourceType Source du texte (manual, lyrics_ovh, whisper, ...).
     * @param string|null $comment Commentaire facultatif.
     * @return LyricsSourceRevision
     */
    public function saveVersion(
        Song $song,
        string $content,
        User $user,
        string $sourceType,
        ?string $comment,
    ): LyricsSourceRevision {
        $content = $this->normaliseContent($content);
        $sourceType = $this->normaliseSource($sourceType);
        $comment = $this->normaliseComment($comment);

        $latest = $this->revisions->findLatestForSong($song);
        if ($latest instanceof LyricsSourceRevision && $latest->getContent() === $content) {
            $latest->updateMetadata($sourceType, $comment, $user);
            $song->setLyricsSourceText($content);
            $song->setLyricsCurrentRevisionId($latest->getId());
            $this->em->flush();
            return $latest;
        }

        $revision = new LyricsSourceRevision($song, $content, $sourceType, $comment, $user);
        $this->em->persist($revision);
        $song->setLyricsSourceText($content);
        $this->em->flush();

        $song->setLyricsCurrentRevisionId($revision->getId());
        $this->em->flush();

        return $revision;
    }

    /**
     * Archive le texte courant des paroles s'il diffère de la dernière révision.
     *
     * @param Song $song Morceau concerné.
     * @param User $user Auteur de l'archivage.
     * @param string $sourceType Source du texte.
     * @param string|null $comment Commentaire facultatif.
     * @return LyricsSourceRevision|null Null si le texte est vide ou déjà archivé.
     */
    public function archiveCurrentIfChanged(
        Song $song,
        User $user,
        string $sourceType = 'manual',
        ?string $comment = null,
    ): ?LyricsSourceRevision {
        $current = $this->normaliseContent((string) $song->getLyricsSourceText());
        if (trim($current) === '') {
            return null;
        }

        $latest = $this->revisions->findLatestForSong($song);
        if ($latest instanceof LyricsSourceRevision && $latest->getContent() === $current) {
            return $latest;
        }

        $revision = new LyricsSourceRevision(
            $song,
            $current,
            $this->normaliseSource($sourceType),
            $this->normaliseComment($comment),
            $user,
        );
        $this->em->persist($revision);
        $this->em->flush();

        return $revision;
    }

    /**
     * Restaure une révision comme texte courant des paroles du morceau.
     *
     * @param Song $song Morceau concerné.
     * @param LyricsSourceRevision $target Révision à restaurer.
     * @param User $user Utilisateur (non utilisé, conservé pour cohérence).
     * @return LyricsSourceRevision
     * @throws \InvalidArgumentException Si la révision n'appartient pas au morceau.
     */
    public function restore(Song $song, LyricsSourceRevision $target, User $user): LyricsSourceRevision
    {
        if ($target->getSong()->getId() !== $song->getId()) {
            throw new \InvalidArgumentException('Revision does not belong to this song.');
        }

        $song->setLyricsSourceText($target->getContent());
        $song->setLyricsCurrentRevisionId($target->getId());
        $this->em->flush();

        return $target;
    }

    /**
     * Supprime une révision de l'historique.
     *
     * @param Song $song Morceau concerné.
     * @param LyricsSourceRevision $revision Révision à supprimer.
     * @return void
     * @throws \InvalidArgumentException Si la révision n'appartient pas au morceau.
     * @throws \LogicException Si la révision est la révision courante (current_revision).
     */
    public function delete(Song $song, LyricsSourceRevision $revision): void
    {
        if ($revision->getSong()->getId() !== $song->getId()) {
            throw new \InvalidArgumentException('Revision does not belong to this song.');
        }

        if ($song->getLyricsCurrentRevisionId() === $revision->getId()) {
            throw new \LogicException('current_revision');
        }

        $this->em->remove($revision);
        $this->em->flush();
    }

    private function normaliseSource(string $sourceType): string
    {
        $sourceType = trim($sourceType);
        return in_array($sourceType, self::SOURCES, true) ? $sourceType : 'other';
    }

    private function normaliseComment(?string $comment): ?string
    {
        if ($comment === null) {
            return null;
        }
        $comment = trim($comment);
        return $comment === '' ? null : mb_substr($comment, 0, 1000);
    }

    private function normaliseContent(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", $content);
    }
}
