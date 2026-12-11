<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Gestion des comptes utilisateurs côté administration : création, mise à
 * jour, changement de mot de passe (hash via UserPasswordHasherInterface),
 * avec validation des rôles (ROLES) et des locales supportées.
 *
 * Dépendances clés : EntityManagerInterface, UserPasswordHasherInterface.
 */
final class UserManager
{
    public const ROLES = ['ROLE_ADMIN', 'ROLE_EDITOR', 'ROLE_READER', 'ROLE_DISPLAY'];

    /**
     * @param EntityManagerInterface $em Gestionnaire d'entités Doctrine.
     * @param UserPasswordHasherInterface $hasher Hasheur de mots de passe.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    /**
     * Crée un compte utilisateur managé (e-mail vérifié d'office).
     *
     * @param string $name Nom affiché.
     * @param string $email Adresse e-mail.
     * @param string|null $plainPassword Mot de passe en clair, null pour aucun.
     * @param string $role Rôle à attribuer (voir ROLES).
     * @param string $locale Langue préférée.
     * @return User
     * @throws \InvalidArgumentException Si le rôle ou la locale est invalide.
     */
    public function create(
        string $name,
        string $email,
        ?string $plainPassword,
        string $role,
        string $locale = 'fr',
    ): User {
        $user = (new User())
            ->setDisplayName($name)
            ->setEmail($email)
            ->setRoles([$this->normaliseRole($role)])
            ->setLocale($this->normaliseLocale($locale))
            ->markEmailVerifiedForManagedAccount();

        if ($plainPassword !== null && $plainPassword !== '') {
            $this->setPassword($user, $plainPassword);
        }

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Met à jour un compte existant (identité, rôle, état actif, locale et
     * éventuellement mot de passe).
     *
     * @param User $user Utilisateur à mettre à jour.
     * @param string $name Nom affiché.
     * @param string $email Adresse e-mail.
     * @param string $role Rôle à attribuer (voir ROLES).
     * @param bool $active Compte actif ou non.
     * @param string|null $plainPassword Nouveau mot de passe en clair, null pour
     *                                   conserver l'actuel.
     * @param string|null $locale Nouvelle langue, null pour conserver l'actuelle.
     * @return void
     * @throws \InvalidArgumentException Si le rôle ou la locale est invalide.
     */
    public function update(
        User $user,
        string $name,
        string $email,
        string $role,
        bool $active,
        ?string $plainPassword = null,
        ?string $locale = null,
    ): void {
        $user
            ->setDisplayName($name)
            ->setEmail($email)
            ->setRoles([$this->normaliseRole($role)])
            ->setActive($active);

        if ($locale !== null) {
            $user->setLocale($this->normaliseLocale($locale));
        }

        if ($plainPassword !== null && $plainPassword !== '') {
            $this->setPassword($user, $plainPassword);
        }

        $this->em->flush();
    }

    /**
     * Change le mot de passe d'un utilisateur et persiste le hash.
     *
     * @param User $user Utilisateur concerné.
     * @param string $plainPassword Nouveau mot de passe en clair.
     * @return void
     */
    public function changePassword(User $user, string $plainPassword): void
    {
        $this->setPassword($user, $plainPassword);
        $this->em->flush();
    }

    /**
     * Hash et affecte le mot de passe d'un utilisateur sans persister (utilisé
     * avant la création du compte).
     *
     * @param User $user Utilisateur concerné.
     * @param string $plainPassword Mot de passe en clair.
     * @return void
     */
    public function hashPassword(User $user, string $plainPassword): void
    {
        $this->setPassword($user, $plainPassword);
    }

    private function setPassword(User $user, string $plainPassword): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
    }

    private function normaliseRole(string $role): string
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported role "%s".', $role));
        }
        return $role;
    }

    private function normaliseLocale(string $locale): string
    {
        if (!in_array($locale, User::SUPPORTED_LOCALES, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported locale "%s".', $locale));
        }
        return $locale;
    }
}
