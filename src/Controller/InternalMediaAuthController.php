<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Song\Song;
use App\Domain\User\User;
use App\Service\SongAccessPolicy;
use App\Service\SongStemPlaybackStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Autorisation interne des médias (contrôleur invocable, pour le serveur web).
 *
 * Point de contrôle d'accès aux fichiers audio de lecture des stems
 * (URL /media/song-{id}/.../playback/...), typiquement appelé en
 * sous-requête par le serveur web (X-Forwarded-Uri) : vérifie le format de
 * l'URL, les droits d'édition sur le morceau (SongAccessPolicy) et la
 * correspondance exacte du chemin demandé avec le chemin attendu.
 * Renvoie 204 si l'accès est autorisé, 403 sinon.
 *
 * Dépendances clés : EntityManagerInterface, SongAccessPolicy,
 * SongStemPlaybackStorage.
 *
 * Route principale : GET /internal/media/auth (app_internal_media_auth).
 */
final class InternalMediaAuthController extends AbstractController
{
    /**
     * GET /internal/media/auth (name: app_internal_media_auth)
     *
     * Autorise (204) ou refuse (403) l'accès à un fichier de lecture d'un
     * stem : l'URL forwardée doit correspondre au pattern attendu, le morceau
     * doit exister, l'utilisateur doit pouvoir l'éditer et le chemin demandé
     * doit être strictement égal au chemin calculé par SongStemPlaybackStorage.
     *
     * @param Request                $request     Requête HTTP (en-tête X-Forwarded-Uri)
     * @param EntityManagerInterface $em          Entity manager Doctrine (repository Song)
     * @param SongAccessPolicy       $songAccess  Politique d'accès aux morceaux (droit d'édition)
     * @param SongStemPlaybackStorage $playback   Stockage de lecture des stems (chemin attendu)
     */
    #[Route('/internal/media/auth', name: 'app_internal_media_auth', methods: ['GET'])]
    public function __invoke(
        Request $request,
        EntityManagerInterface $em,
        SongAccessPolicy $songAccess,
        SongStemPlaybackStorage $playback,
    ): Response {
        $forwardedUri = (string) $request->headers->get('X-Forwarded-Uri', '');
        $path = (string) parse_url($forwardedUri, PHP_URL_PATH);

        if (!preg_match(
            '#^/song-(\d+)/([a-f0-9]{64})/playback/(run-[A-Za-z0-9]+)/([A-Za-z0-9_]+)\.opus$#',
            $path,
            $match,
        )) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $song = $em->getRepository(Song::class)->find((int) $match[1]);
        $user = $this->getUser();

        if (
            !$song instanceof Song
            || !$user instanceof User
            || !$songAccess->canEdit($song, $user, $this->isGranted('ROLE_ADMIN'))
        ) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $expected = $playback->mediaRelativePath($song, $match[4]);
        $requested = ltrim($path, '/');

        if ($expected === null || !hash_equals($expected, $requested)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
