<?php

declare(strict_types=1);

namespace App\Domain\Song;

use App\Domain\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository Doctrine des UserSongStemMix (table user_song_stem_mixes).
 */
final class UserSongStemMixRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserSongStemMix::class);
    }

    /** Retourne les réglages de mixage de l'utilisateur pour le morceau, ou null. */
    public function findForUserAndSong(User $user, Song $song): ?UserSongStemMix
    {
        return $this->findOneBy([
            'user' => $user,
            'song' => $song,
        ]);
    }
}
