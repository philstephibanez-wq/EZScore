<?php
declare(strict_types=1);

namespace App\Controller;

use App\Domain\Song\Song;
use App\Domain\User\User;
use App\Service\LyricsOvhClient;
use App\Service\LyricsSourceHistoryService;
use App\Service\SongAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recherche et import des paroles via l'API Lyrics.ovh
 * (préfixe /song/{id}/lab/lyrics/ovh).
 *
 * API JSON réservée aux éditeurs du morceau (SongAccessPolicy, jeton CSRF
 * requis) : autocomplétion rapide, recherche de paroles (avec contexte
 * artiste/titre du morceau) et import des paroles trouvées, archivées comme
 * nouvelle révision de l'historique des paroles.
 *
 * Dépendances clés : SongAccessPolicy, LyricsOvhClient,
 * LyricsSourceHistoryService.
 *
 * Routes principales : POST /autocomplete, /search, /import.
 */
#[Route('/song/{id}/lab/lyrics/ovh', requirements: ['id' => '\\d+'])]
final class LyricsOvhController extends AbstractController
{
    public function __construct(private readonly SongAccessPolicy $songAccess)
    {
    }


    /**
     * POST /song/{id}/lab/lyrics/ovh/autocomplete (name: app_song_lyrics_ovh_autocomplete)
     *
     * Suggestions d'autocomplétion rapides (LyricsOvhClient::suggestFast,
     * 6 résultats) pour la requête saisie (2..180 caractères) ; renvoie
     * une liste vide si la requête est trop courte. Jeton CSRF requis.
     *
     * @param Song            $song    Morceau concerné (paramètre de route converti par Doctrine)
     * @param Request         $request Requête HTTP (payload JSON query + jeton CSRF)
     * @param LyricsOvhClient $client  Client de l'API Lyrics.ovh
     */
    #[Route('/autocomplete', name: 'app_song_lyrics_ovh_autocomplete', methods: ['POST'])]
    public function autocomplete(Song $song, Request $request, LyricsOvhClient $client): JsonResponse
    {
        $this->requireEditor($song);
        $payload = $request->toArray();

        if (!$this->isCsrfTokenValid(
            'song_lyrics_ovh_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $query = trim((string) ($payload['query'] ?? ''));
        if (mb_strlen($query) < 2 || mb_strlen($query) > 180) {
            return $this->json(['ok' => true, 'results' => []]);
        }

        return $this->json([
            'ok' => true,
            'results' => $client->suggestFast($query, 6),
        ]);
    }

    /**
     * POST /song/{id}/lab/lyrics/ovh/search (name: app_song_lyrics_ovh_search)
     *
     * Recherche de paroles via LyricsOvhClient::search (8 résultats) avec
     * le contexte artiste/titre du morceau ; 422 si la requête est vide ou
     * trop longue. Jeton CSRF requis.
     *
     * @param Song            $song    Morceau concerné (paramètre de route)
     * @param Request         $request Requête HTTP (payload JSON query + jeton CSRF)
     * @param LyricsOvhClient $client  Client de l'API Lyrics.ovh
     */
    #[Route('/search', name: 'app_song_lyrics_ovh_search', methods: ['POST'])]
    public function search(Song $song, Request $request, LyricsOvhClient $client): JsonResponse
    {
        $this->requireEditor($song);
        $payload = $request->toArray();

        if (!$this->isCsrfTokenValid(
            'song_lyrics_ovh_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $query = trim((string) ($payload['query'] ?? ''));
        if ($query === '' || mb_strlen($query) > 180) {
            return $this->json(['error' => 'invalid_query'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'ok' => true,
            'results' => $client->search(
                $query,
                8,
                $song->getArtist(),
                $song->getTitle(),
            ),
        ]);
    }

    /**
     * POST /song/{id}/lab/lyrics/ovh/import (name: app_song_lyrics_ovh_import)
     *
     * Importe les paroles trouvées sur Lyrics.ovh pour le couple
     * artist/title fourni : archive la version courante si elle a changé,
     * puis enregistre les paroles comme nouvelle révision (source
     * 'lyrics_ovh'). 404 si aucune parole n'est trouvée, 422 si les entrées
     * sont invalides. Jeton CSRF requis.
     *
     * @param Song                       $song    Morceau concerné (paramètre de route)
     * @param Request                    $request Requête HTTP (payload JSON artist/title + jeton CSRF)
     * @param LyricsOvhClient            $client  Client de l'API Lyrics.ovh (fetchLyrics)
     * @param LyricsSourceHistoryService $history Service d'historique des paroles
     */
    #[Route('/import', name: 'app_song_lyrics_ovh_import', methods: ['POST'])]
    public function import(
        Song $song,
        Request $request,
        LyricsOvhClient $client,
        LyricsSourceHistoryService $history,
    ): JsonResponse {
        $user = $this->requireEditor($song);
        $payload = $request->toArray();

        if (!$this->isCsrfTokenValid(
            'song_lyrics_ovh_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $artist = trim((string) ($payload['artist'] ?? ''));
        $title = trim((string) ($payload['title'] ?? ''));

        if ($artist === '' || $title === '' || mb_strlen($artist) > 180 || mb_strlen($title) > 180) {
            return $this->json(['error' => 'invalid_song'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $lyrics = $client->fetchLyrics($artist, $title);
        if ($lyrics === null) {
            return $this->json(['error' => 'lyrics_not_found'], Response::HTTP_NOT_FOUND);
        }

        if (mb_strlen($lyrics) > 500000) {
            return $this->json(['error' => 'lyrics_too_large'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $history->archiveCurrentIfChanged(
            $song,
            $user,
            'manual',
            'Sauvegarde automatique avant recherche Lyrics.ovh.',
        );

        $comment = sprintf('Paroles recherchées avec Lyrics.ovh — %s — %s', $artist, $title);
        $revision = $history->saveVersion($song, $lyrics, $user, 'lyrics_ovh', $comment);

        return $this->json([
            'ok' => true,
            'text' => $lyrics,
            'artist' => $artist,
            'title' => $title,
            'revision_id' => $revision->getId(),
        ]);
    }

    private function requireEditor(Song $song): User
    {
        $user = $this->getUser();

        if (!$user instanceof User
            || !$this->songAccess->canEdit($song, $user, $this->isGranted('ROLE_ADMIN'))) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
