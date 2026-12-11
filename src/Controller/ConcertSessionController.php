<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\User;
use App\Service\ConcertSessionStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Sessions de concert EZScore : contrôle maître et API des suiveurs.
 *
 * Permet à un utilisateur authentifié de piloter une session de concert
 * (page de contrôle, création de session avec jeton d'invitation et clé
 * maître, mise à jour de l'état) et expose l'API JSON consommée par les
 * suiveurs (lien d'invitation, join, état client, heartbeat). Les routes
 * API protégées vérifient un jeton CSRF transmis en en-tête.
 *
 * Dépendances clés : ConcertSessionStore (persistance des sessions),
 * CsrfTokenManagerInterface, UrlGeneratorInterface.
 *
 * Routes principales : GET /concert/control, POST /api/concert/session,
 * GET /concert/session/{sessionId} (app_concert_follow).
 */
final class ConcertSessionController extends AbstractController
{
    /**
     * GET /concert/control (name: app_concert_control)
     *
     * Affiche la page de contrôle du concert (maître) avec un jeton CSRF
     * dédié aux appels API. Réservé aux utilisateurs authentifiés (ROLE_USER).
     *
     * @param CsrfTokenManagerInterface $csrf Gestionnaire de jetons CSRF (jeton 'concert_session')
     */
    #[Route('/concert/control', name: 'app_concert_control', methods: ['GET'])]
    public function control(CsrfTokenManagerInterface $csrf): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        return $this->render('concert/control.html.twig', [
            'csrf_token_value' => $csrf->getToken('concert_session')->getValue(),
        ]);
    }

    /**
     * POST /api/concert/session (name: app_concert_session_create)
     *
     * Crée une nouvelle session de concert pour l'utilisateur connecté
     * (ROLE_USER, jeton CSRF en en-tête X-CSRF-Token) et renvoie la
     * session, la clé maître, le jeton d'invitation et l'URL de suivi.
     *
     * @param Request                $request Requête HTTP (en-tête X-CSRF-Token)
     * @param ConcertSessionStore    $store   Stockage des sessions de concert (création)
     * @param UrlGeneratorInterface  $urls    Générateur d'URL (URL absolue de suivi)
     */
    #[Route('/api/concert/session', name: 'app_concert_session_create', methods: ['POST'])]
    public function create(Request $request, ConcertSessionStore $store, UrlGeneratorInterface $urls): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        if (!$this->isCsrfTokenValid('concert_session', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['error' => 'INVALID_CSRF'], 403);
        }

        $user = $this->getUser();
        if (!$user instanceof User || $user->getId() === null) {
            return $this->json(['error' => 'INVALID_USER'], 403);
        }

        $created = $store->create($user);
        $sessionId = (string) $created['session']['id'];
        $inviteToken = (string) $created['invite_token'];
        $followUrl = $urls->generate(
            'app_concert_follow',
            ['sessionId' => $sessionId, 'invite' => $inviteToken],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        return $this->json([
            'session' => $created['session'],
            'master_key' => $created['master_key'],
            'invite_token' => $inviteToken,
            'follow_url' => $followUrl,
        ], 201);
    }

    /**
     * POST /api/concert/session/{sessionId}/state (name: app_concert_session_update)
     *
     * Met à jour l'état d'une session par son maître (ROLE_USER, jetons
     * CSRF et clé maître en en-têtes X-CSRF-Token / X-Concert-Master-Key).
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (en-têtes CSRF/master key, payload JSON de l'état)
     * @param ConcertSessionStore $store     Stockage des sessions (mise à jour d'état)
     */
    #[Route('/api/concert/session/{sessionId}/state', name: 'app_concert_session_update', methods: ['POST'])]
    public function updateState(string $sessionId, Request $request, ConcertSessionStore $store): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        if (!$this->isCsrfTokenValid('concert_session', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['error' => 'INVALID_CSRF'], 403);
        }

        $user = $this->getUser();
        if (!$user instanceof User || $user->getId() === null) {
            return $this->json(['error' => 'INVALID_USER'], 403);
        }

        try {
            $session = $store->updateState(
                $sessionId,
                (int) $user->getId(),
                (string) $request->headers->get('X-Concert-Master-Key'),
                $this->payload($request),
            );
        } catch (\RuntimeException $exception) {
            return $this->storeError($exception);
        }

        return $this->json(['session' => $session]);
    }

    /**
     * GET /api/concert/session/{sessionId}/master-state (name: app_concert_master_state)
     *
     * Renvoie l'état public de la session au maître authentifié par sa clé
     * (en-tête X-Concert-Master-Key) ; 404 si la session n'existe pas.
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (en-tête X-Concert-Master-Key)
     * @param ConcertSessionStore $store     Stockage des sessions (état maître)
     */
    #[Route('/api/concert/session/{sessionId}/master-state', name: 'app_concert_master_state', methods: ['GET'])]
    public function masterState(string $sessionId, Request $request, ConcertSessionStore $store): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $user = $this->getUser();
        if (!$user instanceof User || $user->getId() === null) {
            return $this->json(['error' => 'INVALID_USER'], 403);
        }

        try {
            $session = $store->publicStateForMaster(
                $sessionId,
                (int) $user->getId(),
                (string) $request->headers->get('X-Concert-Master-Key'),
            );
        } catch (\RuntimeException $exception) {
            return $this->storeError($exception);
        }

        if ($session === null) {
            return $this->json(['error' => 'SESSION_NOT_FOUND'], 404);
        }

        return $this->json(['session' => $session]);
    }

    /**
     * GET /concert/session/{sessionId} (name: app_concert_follow)
     *
     * Page de suivi d'une session de concert pour un invité disposant du
     * bon jeton d'invitation (paramètre invite) ; 404 si le lien est
     * invalide ou expiré.
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (paramètre de query 'invite')
     * @param ConcertSessionStore $store     Stockage des sessions (vérification du droit de rejoindre)
     */
    #[Route('/concert/session/{sessionId}', name: 'app_concert_follow', methods: ['GET'])]
    public function follow(string $sessionId, Request $request, ConcertSessionStore $store): Response
    {
        $inviteToken = (string) $request->query->get('invite', '');
        if (!$store->canJoin($sessionId, $inviteToken)) {
            return new Response('Session EZScore invalide ou expirée.', 404);
        }

        return $this->render('concert/follow.html.twig', [
            'session_id' => $sessionId,
            'invite_token' => $inviteToken,
        ]);
    }

    /**
     * POST /api/concert/session/{sessionId}/join (name: app_concert_session_join)
     *
     * Rejoint une session de concert en tant que suiveur (payload JSON :
     * invite_token, name, device_type) ; renvoie les identifiants client
     * (id + clé) à utiliser pour les appels suivants. Public : la validité
     * du jeton d'invitation fait foi.
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (payload JSON d'invitation)
     * @param ConcertSessionStore $store     Stockage des sessions (ajout d'un client)
     */
    #[Route('/api/concert/session/{sessionId}/join', name: 'app_concert_session_join', methods: ['POST'])]
    public function join(string $sessionId, Request $request, ConcertSessionStore $store): JsonResponse
    {
        $payload = $this->payload($request);

        try {
            $joined = $store->join(
                $sessionId,
                (string) ($payload['invite_token'] ?? ''),
                (string) ($payload['name'] ?? 'Follower'),
                (string) ($payload['device_type'] ?? 'browser'),
            );
        } catch (\RuntimeException $exception) {
            return $this->storeError($exception);
        }

        return $this->json($joined, 201);
    }

    /**
     * GET /api/concert/session/{sessionId}/client-state (name: app_concert_client_state)
     *
     * Renvoie l'état de la session au suiveur authentifié par ses
     * identifiants client (en-têtes X-Concert-Client-Id / X-Concert-Client-Key),
     * sans mise en cache.
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (en-têtes client id/key)
     * @param ConcertSessionStore $store     Stockage des sessions (état client)
     */
    #[Route('/api/concert/session/{sessionId}/client-state', name: 'app_concert_client_state', methods: ['GET'])]
    public function clientState(string $sessionId, Request $request, ConcertSessionStore $store): JsonResponse
    {
        try {
            $session = $store->stateForClient(
                $sessionId,
                (string) $request->headers->get('X-Concert-Client-Id'),
                (string) $request->headers->get('X-Concert-Client-Key'),
            );
        } catch (\RuntimeException $exception) {
            return $this->storeError($exception);
        }

        return $this->json(['session' => $session], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * POST /api/concert/session/{sessionId}/heartbeat (name: app_concert_client_heartbeat)
     *
     * Heartbeat d'un suiveur : maintient sa présence dans la session et
     * renvoie l'état courant (identifiants client en en-têtes).
     *
     * @param string              $sessionId Identifiant de la session
     * @param Request             $request   Requête HTTP (en-têtes client id/key)
     * @param ConcertSessionStore $store     Stockage des sessions (heartbeat)
     */
    #[Route('/api/concert/session/{sessionId}/heartbeat', name: 'app_concert_client_heartbeat', methods: ['POST'])]
    public function heartbeat(string $sessionId, Request $request, ConcertSessionStore $store): JsonResponse
    {
        try {
            $session = $store->heartbeat(
                $sessionId,
                (string) $request->headers->get('X-Concert-Client-Id'),
                (string) $request->headers->get('X-Concert-Client-Key'),
            );
        } catch (\RuntimeException $exception) {
            return $this->storeError($exception);
        }

        return $this->json(['session' => $session]);
    }

    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }

    private function storeError(\RuntimeException $exception): JsonResponse
    {
        $code = $exception->getMessage();

        return match ($code) {
            'SESSION_NOT_FOUND' => $this->json(['error' => $code], 404),
            'SESSION_FULL' => $this->json(['error' => $code], 409),
            'INVALID_INVITE',
            'INVALID_CLIENT',
            'INVALID_CLIENT_KEY',
            'NOT_MASTER',
            'INVALID_MASTER_KEY' => $this->json(['error' => $code], 403),
            default => $this->json(['error' => 'SESSION_ERROR'], 500),
        };
    }
}
