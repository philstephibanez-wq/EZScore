<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\User\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Vérificateur d'état du compte utilisateur (UserChecker Symfony).
 *
 * Rôle dans la chaîne de sécurité : contrôle du compte en amont
 * (checkPreAuth) et en aval (checkPostAuth) de l'authentification, pour
 * bloquer la connexion des comptes désactivés ou dont l'adresse e-mail
 * n'est pas vérifiée, quel que soit le moyen d'authentification
 * (formulaire ou Google OAuth2).
 */
final class ActiveUserChecker implements UserCheckerInterface
{
    /**
     * Contrôle avant authentification : refuse l'accès si le compte est
     * inactif ou si l'adresse e-mail n'a pas été vérifiée.
     *
     * @throws CustomUserMessageAccountStatusException si le compte est désactivé ou l'e-mail non vérifié
     */
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if (!$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('auth.account.disabled');
        }

        if (!$user->isEmailVerified()) {
            throw new CustomUserMessageAccountStatusException('auth.account.email_not_verified');
        }
    }

    /**
     * Contrôle après authentification : aucune vérification supplémentaire,
     * toutes les règles d'état du compte sont appliquées en amont.
     */
    public function checkPostAuth(UserInterface $user): void
    {
    }
}
