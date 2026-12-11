<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Authentification : page de connexion et déconnexion.
 *
 * Affiche le formulaire de connexion (avec option Google OAuth si
 * GOOGLE_CLIENT_ID est configuré) ; redirige vers la première exécution si
 * aucun compte n'existe, ou vers le catalogue si déjà connecté.
 * La route /logout est interceptée par le pare-feu de sécurité.
 *
 * Dépendances clés : AuthenticationUtils (dernier identifiant/erreur),
 * UserRepository (test de base vide).
 *
 * Routes principales : GET|POST /login (app_login), GET /logout (app_logout).
 */
final class SecurityController extends AbstractController
{
    /**
     * GET|POST /login (name: app_login)
     *
     * Affiche la page de connexion avec le dernier identifiant saisi et
     * l'éventuelle erreur d'authentification ; indique si la connexion Google
     * est disponible. Redirige vers app_first_run (base vide) ou app_catalog
     * (déjà connecté).
     *
     * @param AuthenticationUtils $auth    Utilitaires d'authentification (dernier nom d'utilisateur, erreur)
     * @param UserRepository      $users   Repository des utilisateurs (test de base vide)
     * @param Request             $request Requête HTTP (locale)
     */
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth, UserRepository $users, Request $request): Response
    {
        if ($users->countAll() === 0) {
            return $this->redirectToRoute('app_first_run', ['_locale' => $request->getLocale()]);
        }

        if ($this->getUser()) {
            return $this->redirectToRoute('app_catalog', ['_locale' => $request->getLocale()]);
        }

        return $this->render('auth/login.html.twig', [
            'last_username' => $auth->getLastUsername(),
            'error' => $auth->getLastAuthenticationError(),
            'google_enabled' => (string) ($_ENV['GOOGLE_CLIENT_ID'] ?? '') !== '',
        ]);
    }

    /**
     * GET /logout (name: app_logout)
     *
     * Route de déconnexion : jamais exécutée, elle est interceptée par le
     * pare-feu de sécurité (Symfony) qui termine la session.
     */
    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by firewall.');
    }
}
