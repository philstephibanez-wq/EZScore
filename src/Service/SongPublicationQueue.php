<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Song\Song;
use App\Domain\Song\SongPublicationMailJob;
use Doctrine\ORM\EntityManagerInterface;

/**
 * File d'attente des envois d'e-mails de publication de morceaux : une tâche
 * (SongPublicationMailJob) par morceau publié, sans doublon.
 *
 * Dépendances clés : EntityManagerInterface.
 */
final class SongPublicationQueue
{
    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Enfile l'envoi des e-mails de publication pour un morceau publié.
     *
     * @param Song $song Morceau concerné.
     * @return bool true si une tâche a été créée, false si le morceau n'est pas
     *              publié ou si une tâche existe déjà.
     */
    public function enqueue(Song $song): bool
    {
        if (!$song->isPublished()) {
            return false;
        }

        $existing = $this->em->getRepository(SongPublicationMailJob::class)->findOneBy([
            'song' => $song,
        ]);

        if ($existing instanceof SongPublicationMailJob) {
            return false;
        }

        $this->em->persist(new SongPublicationMailJob($song));
        $this->em->flush();

        return true;
    }
}
