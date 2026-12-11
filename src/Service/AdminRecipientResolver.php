<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\User\User;
use App\Domain\User\UserRepository;

/**
 * Résout le destinataire administrateur de référence d'EZScore (premier compte
 * admin créé) pour les envois système.
 *
 * Dépendances clés : UserRepository.
 */
final class AdminRecipientResolver
{
    /**
     * @param UserRepository $users Dépôt des utilisateurs.
     */
    public function __construct(
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Retourne l'administrateur de référence (premier compte créé).
     *
     * @return User
     * @throws \RuntimeException Si aucun admin n'existe ou si son e-mail est invalide.
     */
    public function resolve(): User
    {
        $admin = $this->users->findFirstCreatedAdmin();

        if (!$admin instanceof User || !filter_var($admin->getEmail(), FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('EZScore first-run administrator email is unavailable.');
        }

        return $admin;
    }

    /**
     * Retourne l'adresse e-mail de l'administrateur de référence.
     *
     * @return string
     */
    public function email(): string
    {
        return $this->resolve()->getEmail();
    }
}
