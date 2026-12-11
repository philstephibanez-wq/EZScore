<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\User;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Connexion OAuth2 Google (KnpOAuth2ClientBundle).
 *
 * Démarre le flux OAuth2 Google (localisé /fr/connect/google et
 * /en/connect/google) si GOOGLE_CLIENT_ID est configuré, sinon redirige
 * vers la connexion avec un message d'erreur. La route de retour
 * (/connect/google/check, URL fixe enregistrée dans Google Console)
 * finalise la connexion et redirige vers le tableau de bord dans la
 * locale de l'utilisateur.
 *
 * Dépendances clés : ClientRegistry (client OAuth2 'google_main').
 *
 * Routes principales : GET /connect/google (connect_google_start),
 * GET /connect/google/check (connect_google_check).
 */
final class GoogleOAuthController extends AbstractController
{
    /**
     * GET /fr/connect/google ou /en/connect/google (name: connect_google_start)
     *
     * Lance la redirection vers la page de consentement Google avec les
     * scopes 'email' et 'profile'. Si GOOGLE_CLIENT_ID n'est pas défini,
     * affiche une erreur et redirige vers la page de connexion.
     *
     * @param ClientRegistry $clients Registre des clients OAuth2 (client 'google_main')
     */
    #[Route(
        path: ['fr' => '/fr/connect/google', 'en' => '/en/connect/google'],
        name: 'connect_google_start',
        methods: ['GET'],
    )]
    public function start(ClientRegistry $clients): Response
    {
        if ((string) ($_ENV['GOOGLE_CLIENT_ID'] ?? '') === '') {
            $this->addFlash('error', 'auth.google.not_configured');
            return $this->redirectToRoute('app_login');
        }

        return $clients->getClient('google_main')->redirect(
            ['email', 'profile'],
            ['prompt' => 'select_account'],
        );
    }

    // Must remain exactly this URL: it is registered in Google Console.
    /**
     * GET /connect/google/check (name: connect_google_check)
     *
     * URL de retour du flux OAuth2 Google (enregistrée telle quelle dans
     * Google Console) : la connexion est finalisée par l'authenticator ;
     * redirige vers le tableau de bord dans la locale de l'utilisateur
     * ('fr' par défaut).
     *
     * @param Request $request Requête HTTP (session pour la locale)
     */
    #[Route('/connect/google/check', name: 'connect_google_check', methods: ['GET'])]
    public function check(Request $request): Response
    {
        $user = $this->getUser();
        $locale = $user instanceof User
            ? $user->getLocale()
            : (string) $request->getSession()->get('_locale', 'fr');

        if (!in_array($locale, User::SUPPORTED_LOCALES, true)) {
            $locale = 'fr';
        }

        return $this->redirectToRoute('app_dashboard', ['_locale' => $locale]);
    }
}
