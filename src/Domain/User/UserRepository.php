<?php

declare(strict_types=1);

namespace App\Domain\User;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository Doctrine des User (table users) : recherche par e-mail, Google, jeton d'activation et statistiques.
 */
final class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /** Nombre total de comptes utilisateur. */
    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Nombre d'administrateurs actifs (au moins un requis pour la configuration initiale). */
    public function countActiveAdmins(): int
    {
        $activeUsers = $this->findBy(['active' => true]);

        return count(array_filter(
            $activeUsers,
            static fn(User $user): bool => in_array('ROLE_ADMIN', $user->getRoles(), true),
        ));
    }

    /** Retourne le premier compte créé ayant le rôle ROLE_ADMIN (admin initial), ou null. */
    public function findFirstCreatedAdmin(): ?User
    {
        foreach ($this->findBy([], ['id' => 'ASC']) as $user) {
            if ($user instanceof User && in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return $user;
            }
        }

        return null;
    }

    /** Retourne l'utilisateur associé à ce 'sub' Google (connexion OAuth), ou null. */
    public function findByGoogleSub(string $sub): ?User
    {
        return $this->findOneBy(['googleSub' => $sub]);
    }

    /**
     * Retourne l'utilisateur correspondant au jeton d'activation brut (comparé via son hash SHA-256).
     * Retourne null si le jeton n'a pas le format SHA-256 hexadécimal attendu.
     */
    public function findByActivationToken(string $rawToken): ?User
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
            return null;
        }

        return $this->findOneBy([
            'activationTokenHash' => hash('sha256', $rawToken),
        ]);
    }
}
