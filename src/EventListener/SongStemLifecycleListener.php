<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Domain\Song\Song;
use App\Service\SongStemStorage;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Listener Doctrine du cycle de vie des stems de chanson.
 *
 * Événement écouté : Doctrine\ORM\Events::postRemove (priorité par défaut).
 *
 * Rôle : lorsqu'une entité Song est supprimée, purge les fichiers stems
 * associés via SongStemStorage::deleteForSong() afin d'éviter les orphelins
 * sur le stockage.
 */
#[AsDoctrineListener(event: Events::postRemove)]
final class SongStemLifecycleListener
{
    public function __construct(
        private readonly SongStemStorage $storage,
    ) {}

    public function postRemove(PostRemoveEventArgs $event): void
    {
        $entity = $event->getObject();

        if ($entity instanceof Song) {
            $this->storage->deleteForSong($entity);
        }
    }
}
