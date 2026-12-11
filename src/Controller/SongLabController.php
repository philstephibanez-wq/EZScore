<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Song\Song;
use App\Domain\Song\SongTimelineEvent;
use App\Domain\Song\SongTimelineEventRepository;
use App\Domain\Song\SongCollaboratorRepository;
use App\Domain\Song\UserSongStemMixRepository;
use App\Domain\User\User;
use App\Service\ChordTimelineAnalysisService;
use App\Service\SongChordJobService;
use App\Service\SongStemPlaybackStorage;
use App\Service\SongWorkflowState;
use App\Service\SongAccessPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Laboratoire d'analyse d'un morceau (préfixe /song/{id}/lab).
 *
 * Espace réservé aux éditeurs du morceau (SongAccessPolicy) pour piloter
 * le workflow d'analyse : tableau de bord, ChordsLab (profil d'accords,
 * réglages capo/signature, filtre de bruit, surcharges manuelles d'accords,
 * lancement et suivi du job d'analyse), LyricsLab (texte source, lancement
 * et suivi des jobs d'extraction/alignement, correction mot à mot) et page
 * de publication. La plupart des écritures exigent un jeton CSRF.
 *
 * Dépendances clés : SongAccessPolicy, SongWorkflowState,
 * SongChordJobService, SongLyricsJobService, ChordTimelineAnalysisService,
 * SongTimelineEventRepository, UserSongStemMixRepository,
 * SongStemPlaybackStorage, EntityManagerInterface.
 *
 * Routes principales : GET /analysis, /chords, /lyrics, /publication ;
 * POST /chords/analyze, /chords/settings, /lyrics/analyze, etc.
 */
#[Route('/song/{id}/lab', requirements: ['id' => '\d+'])]
final class SongLabController extends AbstractController
{
    public function __construct(private readonly SongAccessPolicy $songAccess) {}

    private const TIME_SIGNATURES = [
        'auto',
        '2/2', '2/4',
        '3/2', '3/4', '3/8',
        '4/2', '4/4', '4/8',
        '5/4', '5/8',
        '6/4', '6/8',
        '7/4', '7/8',
        '8/8',
        '9/8',
        '10/8',
        '11/8',
        '12/8', '12/16',
        '13/8', '13/16',
        '14/8',
        '15/8', '15/16',
        '16/8',
    ];

    /**
     * GET /song/{id}/lab/analysis (name: app_song_analysis_lab)
     *
     * Tableau de bord d'analyse du morceau : état du workflow (SongWorkflowState)
     * et collaborateurs. Éditeur du morceau requis.
     *
     * @param Song                       $song          Morceau concerné (paramètre de route converti par Doctrine)
     * @param SongWorkflowState          $workflow      Service d'état du workflow d'analyse
     * @param SongCollaboratorRepository $collaborators Repository des collaborateurs du morceau
     */
    #[Route('/analysis', name: 'app_song_analysis_lab', methods: ['GET'])]
    public function analysis(Song $song, SongWorkflowState $workflow, SongCollaboratorRepository $collaborators): Response
    {
        $this->requireEditor($song);
        return $this->render('song/analysis_dashboard.html.twig', ['song'=>$song,'workflow'=>$workflow->forSong($song),'collaborators'=>$collaborators->findForSong($song)]);
    }

    /**
     * GET /song/{id}/lab/chords (name: app_song_chordslab)
     *
     * Page ChordsLab : accords du morceau pour les trois profils
     * (beginner/intermediate/expert), beats, signatures disponibles, mixage
     * des stems de l'utilisateur et état de la lecture. Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param UserSongStemMixRepository   $mixes    Repository des mixages de stems
     * @param SongStemPlaybackStorage     $playback Stockage de lecture des stems
     */
    #[Route('/chords', name: 'app_song_chordslab', methods: ['GET'])]
    public function chords(
        Song $song,
        SongTimelineEventRepository $timeline,
        UserSongStemMixRepository $mixes,
        SongStemPlaybackStorage $playback,
    ): Response {
        $user = $this->requireEditor($song);
        $activeProfile = $song->getChordAnalysisLevel();
        $profiles = [];

        foreach (['beginner', 'intermediate', 'expert'] as $profile) {
            $profiles[$profile] = array_map(
                static fn (SongTimelineEvent $event): array => [
                    'id' => $event->getId(),
                    'start_ms' => $event->getStartMs(),
                    'end_ms' => $event->getEndMs(),
                    'measure_index' => $event->getMeasureIndex(),
                    'beat_index' => $event->getBeatIndex(),
                    'subdivision_index' => $event->getSubdivisionIndex(),
                    'original' => $event->getOriginalValue(),
                    'override' => $event->getOverrideValue(),
                    'effective' => $event->getEffectiveValue(),
                ],
                $timeline->findChordEventsForProfile($song, $profile),
            );
        }

        return $this->render('song/chordslab.html.twig', [
            'song' => $song,
            'chord_profile' => $activeProfile,
            'chord_profiles' => $profiles,
            'chord_events' => $profiles[$activeProfile] ?? [],
            'beat_events' => array_map(
                static fn (SongTimelineEvent $event): array => [
                    'id' => $event->getId(),
                    'start_ms' => $event->getStartMs(),
                    'measure_index' => $event->getMeasureIndex(),
                    'beat_index' => $event->getBeatIndex(),
                    'subdivision_index' => $event->getSubdivisionIndex(),
                ],
                $timeline->findBeatEvents($song),
            ),
            'time_signatures' => self::TIME_SIGNATURES,
            'stem_mix_settings' => $mixes->findForUserAndSong($user, $song)?->getSettings() ?? [],
            'playback_ready' => $playback->isReady($song),
            'has_chord_overrides' => (bool) array_filter(
                $profiles[$activeProfile] ?? [],
                static fn (array $event): bool => ($event['override'] ?? null) !== null && trim((string) $event['override']) !== ''
            ),
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/analyze (name: app_song_chordslab_analyze)
     *
     * Lance le job d'analyse des accords du morceau (SongChordJobService::queue)
     * après avoir enregistré le filtre de bruit ; jeton CSRF requis et stems
     * terminés exigés (workflow). Éditeur requis.
     *
     * @param Song                   $song     Morceau concerné (paramètre de route)
     * @param Request                $request  Requête HTTP (champ filter_noise + jeton CSRF)
     * @param SongChordJobService    $chordJobs Service de jobs d'accords (mise en file)
     * @param SongWorkflowState      $workflow Service d'état du workflow (can_chords)
     * @param EntityManagerInterface $em       Entity manager Doctrine (flush)
     */
    #[Route('/chords/analyze', name: 'app_song_chordslab_analyze', methods: ['POST'])]
    public function analyzeChords(
        Song $song,
        Request $request,
        SongChordJobService $chordJobs,
        SongWorkflowState $workflow,
        EntityManagerInterface $em,
    ): Response {
        $user = $this->requireEditor($song);

        if (!$this->isCsrfTokenValid(
            'song_chordslab_analyze_'.$song->getId(),
            (string) $request->request->get('_token'),
        )) {
            throw $this->createAccessDeniedException();
        }

        if (!$workflow->forSong($song)['can_chords']) {
            $this->addFlash('error','Les stems doivent être terminés avant l’analyse des accords.');
            return $this->redirectToRoute('app_song_analysis_lab',['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
        }
        $filterNoise = $request->request->getBoolean('filter_noise');
        $song->setChordNoiseFilterEnabled($filterNoise);
        $em->flush();
        $chordJobs->queue($song, $user, $song->isChordNoiseFilterEnabled());

        return $this->redirectToRoute('app_song_chordslab', [
            '_locale' => $request->getLocale(),
            'id' => $song->getId(),
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/noise-filter (name: app_song_chordslab_noise_filter)
     *
     * Active/désactive le filtre de bruit pour l'analyse des accords (payload
     * JSON 'enabled' + jeton CSRF). Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (payload JSON + jeton CSRF)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
    #[Route('/chords/noise-filter', name: 'app_song_chordslab_noise_filter', methods: ['POST'])]
    public function saveChordNoiseFilter(Song $song, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->requireEditor($song);
        $payload = $request->toArray();
        if (!$this->isCsrfTokenValid('song_chordslab_noise_filter_'.$song->getId(), (string) ($payload['_token'] ?? ''))) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }
        $song->setChordNoiseFilterEnabled((bool) ($payload['enabled'] ?? false));
        $em->flush();
        return $this->json(['ok' => true, 'enabled' => $song->isChordNoiseFilterEnabled()]);
    }

    /**
     * GET /song/{id}/lab/chords/status (name: app_song_chordslab_status)
     *
     * Renvoie le statut du dernier job d'analyse d'accords du morceau
     * (statut, progression, erreur) ou {"status": "none"}. Éditeur requis.
     *
     * @param Song                $song      Morceau concerné (paramètre de route)
     * @param SongChordJobService $chordJobs Service de jobs d'accords (dernier job)
     */
    #[Route('/chords/status', name: 'app_song_chordslab_status', methods: ['GET'])]
    public function chordStatus(Song $song, SongChordJobService $chordJobs): JsonResponse
    {
        $this->requireEditor($song);
        $job = $chordJobs->latest($song);

        if (!$job) {
            return $this->json(['status' => 'none', 'progress' => 0]);
        }

        return $this->json([
            'job_id' => $job->getId(),
            'status' => $job->getStatus()->value,
            'progress' => $job->getProgress(),
            'error' => $job->getErrorCode(),
        ]);
    }



    /**
     * GET /song/{id}/lab/chords/profile/{profile} (name: app_song_chordslab_profile_data)
     *
     * Renvoie les événements d'accords du morceau pour le profil demandé
     * (beginner|intermediate|expert) ; 422 si le profil est invalide.
     * Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route)
     * @param string                      $profile  Profil d'accords demandé (paramètre de route)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     */
    #[Route('/chords/profile/{profile}', name: 'app_song_chordslab_profile_data', methods: ['GET'])]
    public function chordProfileData(
        Song $song,
        string $profile,
        SongTimelineEventRepository $timeline,
    ): JsonResponse {
        $this->requireEditor($song);

        if (!in_array($profile, ['beginner', 'intermediate', 'expert'], true)) {
            return $this->json(['error' => 'invalid_profile'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $events = array_map(
            static fn (SongTimelineEvent $event): array => [
                'id' => $event->getId(),
                'start_ms' => $event->getStartMs(),
                'end_ms' => $event->getEndMs(),
                'measure_index' => $event->getMeasureIndex(),
                'beat_index' => $event->getBeatIndex(),
                'subdivision_index' => $event->getSubdivisionIndex(),
                'original' => $event->getOriginalValue(),
                'override' => $event->getOverrideValue(),
                'effective' => $event->getEffectiveValue(),
            ],
            $timeline->findChordEventsForProfile($song, $profile),
        );

        return $this->json([
            'profile' => $profile,
            'count' => count($events),
            'events' => $events,
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/profile (name: app_song_chordslab_profile)
     *
     * Enregistre le profil d'analyse des accords du morceau (beginner/
     * intermediate/expert, payload JSON + jeton CSRF) ; 422 si invalide.
     * Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (payload JSON profile + jeton CSRF)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
    #[Route('/chords/profile', name: 'app_song_chordslab_profile', methods: ['POST'])]
    public function saveChordProfile(
        Song $song,
        Request $request,
        EntityManagerInterface $em,
    ): JsonResponse {
        $this->requireEditor($song);
        $payload = $request->toArray();

        if (!$this->isCsrfTokenValid(
            'song_chordslab_profile_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $profile = trim((string) ($payload['profile'] ?? ''));
        if (!in_array($profile, ['beginner', 'intermediate', 'expert'], true)) {
            return $this->json(['error' => 'invalid_profile'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $song->setChordAnalysisLevel($profile);
        $em->flush();

        return $this->json(['ok' => true, 'profile' => $profile]);
    }

    /**
     * POST /song/{id}/lab/chords/settings (name: app_song_chordslab_settings)
     *
     * Enregistre les réglages du morceau (capo, signature, profil d'accords ;
     * jeton CSRF requis) et répond en JSON si le client demande du JSON.
     * Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (champs capo, time_signature, chord_analysis_level + jeton CSRF)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
    #[Route('/chords/settings', name: 'app_song_chordslab_settings', methods: ['POST'])]
    public function saveChordSettings(
        Song $song,
        Request $request,
        EntityManagerInterface $em,
    ): Response {
        $this->requireEditor($song);

        if (!$this->isCsrfTokenValid(
            'song_chordslab_settings_'.$song->getId(),
            (string) $request->request->get('_token'),
        )) {
            throw $this->createAccessDeniedException();
        }

        $capo = (int) $request->request->get('capo', 0);
        $signature = trim((string) $request->request->get('time_signature', '4/4'));
        $level = trim((string) $request->request->get('chord_analysis_level', 'intermediate'));

        try {
            $song
                ->setCapo($capo)
                ->setTimeSignature($signature)
                ->setChordAnalysisLevel($level);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', 'chordslab.settings.invalid');

            return $this->redirectToRoute('app_song_chordslab', [
                '_locale' => $request->getLocale(),
                'id' => $song->getId(),
            ]);
        }


        $em->flush();

        if ($request->getPreferredFormat() === 'json' || str_contains((string) $request->headers->get('Accept'), 'application/json')) {
            return $this->json([
                'ok' => true,
                'capo' => $song->getCapo(),
                'time_signature' => $song->getTimeSignature(),
                'profile' => $song->getChordAnalysisLevel(),
            ]);
        }

        $this->addFlash('success', 'chordslab.settings.saved');

        return $this->redirectToRoute('app_song_chordslab', [
            '_locale' => $request->getLocale(),
            'id' => $song->getId(),
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/beat/{beatId} (name: app_song_chordslab_beat_override)
     *
     * Pose (ou réinitialise avec '.') une surcharge manuelle d'accord sur le
     * beat donné pour le profil courant (payload JSON chord + jeton CSRF) ;
     * crée l'événement d'accord s'il n'existe pas. 404 si le beat n'appartient
     * pas au morceau, 422 si l'accord est invalide. Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route)
     * @param int                         $beatId   Identifiant du beat (paramètre de route)
     * @param Request                     $request  Requête HTTP (payload JSON chord/profile + jeton CSRF)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param EntityManagerInterface      $em       Entity manager Doctrine (persist + flush)
     */
    #[Route('/chords/beat/{beatId}', name: 'app_song_chordslab_beat_override', requirements: ['beatId' => '\d+'], methods: ['POST'])]
    public function saveChordAtBeat(
        Song $song,
        int $beatId,
        Request $request,
        SongTimelineEventRepository $timeline,
        EntityManagerInterface $em,
    ): JsonResponse {
        $this->requireEditor($song);
        $payload = $request->toArray();

        if (!$this->isCsrfTokenValid(
            'song_chordslab_edit_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $profile = trim((string) ($payload['profile'] ?? $song->getChordAnalysisLevel()));
        if (!in_array($profile, ['beginner', 'intermediate', 'expert'], true)) {
            return $this->json(['error' => 'invalid_profile'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $beat = $timeline->find($beatId);
        if (!$beat instanceof SongTimelineEvent
            || $beat->getSong()->getId() !== $song->getId()
            || $beat->getEventType() !== SongTimelineEvent::TYPE_BEAT) {
            return $this->json(['error' => 'beat_not_found'], Response::HTTP_NOT_FOUND);
        }

        $chord = trim((string) ($payload['chord'] ?? ''));
        $chord = preg_replace('/^\\[([^\\]]+)\\]$/', '$1', $chord) ?? $chord;
        $chord = preg_replace('/^([A-G](?:#|b)?)maj$/', '$1', $chord) ?? $chord;

        if ($chord === '-') {
            return $this->json(['error' => 'continuation_is_display_only'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($chord !== '.'
            && ($chord === '' || mb_strlen($chord) > 32
                || !preg_match('/^[A-G](?:#|b)?[A-Za-z0-9()+#b°øΔ\\/-]*$/u', $chord))) {
            return $this->json(['error' => 'invalid_chord'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $event = null;
        foreach ($timeline->findChordEventsForProfile($song, $profile) as $candidate) {
            if ($candidate->getStartMs() === $beat->getStartMs()) {
                $event = $candidate;
                break;
            }
        }

        if (!$event instanceof SongTimelineEvent) {
            $event = (new SongTimelineEvent($song, SongTimelineEvent::TYPE_CHORD, $beat->getStartMs()))
                ->setPosition($beat->getMeasureIndex(), $beat->getBeatIndex(), $beat->getSubdivisionIndex())
                ->setOriginalValue('.')
                ->setPayload([
                    'confidence' => 0.0,
                    'profile' => $profile,
                    'analysis_level' => $profile,
                    'analysis_version' => 'manual-beat-r35.9',
                ]);
            $em->persist($event);
        }

        if ($chord === '.') {
            $event->resetOverride();
        } else {
            $event->setOverrideValue($chord);
        }
        $em->flush();

        return $this->json([
            'ok' => true,
            'id' => $event->getId(),
            'start_ms' => $event->getStartMs(),
            'measure_index' => $event->getMeasureIndex(),
            'beat_index' => $event->getBeatIndex(),
            'original' => $event->getOriginalValue(),
            'override' => $event->getOverrideValue(),
            'effective' => $event->getEffectiveValue(),
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/event/{eventId} (name: app_song_chordslab_event)
     *
     * Pose une surcharge manuelle d'accord sur un événement d'accord
     * existant (payload JSON chord + jeton CSRF) ; 404 si l'événement
     * n'appartient pas au morceau, 422 si l'accord est invalide.
     * Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route)
     * @param int                         $eventId  Identifiant de l'événement d'accord (paramètre de route)
     * @param Request                     $request  Requête HTTP (payload JSON chord + jeton CSRF)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param EntityManagerInterface      $em       Entity manager Doctrine (flush)
     */
    #[Route('/chords/event/{eventId}', name: 'app_song_chordslab_event', requirements: ['eventId' => '\d+'], methods: ['POST'])]
    public function saveChordOverride(
        Song $song,
        int $eventId,
        Request $request,
        SongTimelineEventRepository $timeline,
        EntityManagerInterface $em,
    ): JsonResponse {
        $this->requireEditor($song);

        $payload = $request->toArray();
        if (!$this->isCsrfTokenValid(
            'song_chordslab_edit_'.$song->getId(),
            (string) ($payload['_token'] ?? ''),
        )) {
            return $this->json(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
        }

        $event = $timeline->find($eventId);
        if (!$event instanceof SongTimelineEvent
            || $event->getSong()->getId() !== $song->getId()
            || $event->getEventType() !== SongTimelineEvent::TYPE_CHORD) {
            return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
        }

        $chord = trim((string) ($payload['chord'] ?? ''));
        $chord = preg_replace('/^\[([^\]]+)\]$/', '$1', $chord) ?? $chord;
        // Plain major triads use standard compact spelling: C, not redundant Cmaj.
        $chord = preg_replace('/^([A-G](?:#|b)?)maj$/', '$1', $chord) ?? $chord;
        if ($chord === '' || mb_strlen($chord) > 32 || !preg_match('/^[A-G](?:#|b)?[A-Za-z0-9()+#b°øΔ\/-]*$/u', $chord)) {
            return $this->json(['error' => 'invalid_chord'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $event->setOverrideValue($chord);
        $em->flush();

        return $this->json([
            'ok' => true,
            'id' => $event->getId(),
            'original' => $event->getOriginalValue(),
            'override' => $event->getOverrideValue(),
            'effective' => $event->getEffectiveValue(),
        ]);
    }

    /**
     * POST /song/{id}/lab/chords/reset (name: app_song_chordslab_reset)
     *
     * Réinitialise toutes les surcharges manuelles d'accords du profil
     * courant du morceau (jeton CSRF requis). Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route)
     * @param Request                     $request  Requête HTTP (jeton CSRF)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param EntityManagerInterface      $em       Entity manager Doctrine (flush)
     */
    #[Route('/chords/reset', name: 'app_song_chordslab_reset', methods: ['POST'])]
    public function resetChordOverrides(
        Song $song,
        Request $request,
        SongTimelineEventRepository $timeline,
        EntityManagerInterface $em,
    ): Response {
        $this->requireEditor($song);

        if (!$this->isCsrfTokenValid(
            'song_chordslab_reset_'.$song->getId(),
            (string) $request->request->get('_token'),
        )) {
            throw $this->createAccessDeniedException();
        }

        $profile = $song->getChordAnalysisLevel();
        foreach ($timeline->findChordEventsForProfile($song, $profile) as $event) {
            $event->resetOverride();
        }

        $em->flush();
        $this->addFlash('success', 'chordslab.reset.done');

        return $this->redirectToRoute('app_song_chordslab', [
            '_locale' => $request->getLocale(),
            'id' => $song->getId(),
        ]);
    }

    /**
     * GET /song/{id}/lab/lyrics (name: app_song_lyricslab)
     *
     * Page LyricsLab : paroles alignées du morceau (événements lyric), accords
     * et beats du profil courant, mixage des stems et état de la lecture ;
     * exige que les accords soient terminés (workflow can_lyrics).
     * Éditeur requis.
     *
     * @param Song                        $song     Morceau concerné (paramètre de route converti par Doctrine)
     * @param SongWorkflowState           $workflow Service d'état du workflow (can_lyrics)
     * @param Request                     $request  Requête HTTP
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param UserSongStemMixRepository   $mixes    Repository des mixages de stems
     * @param SongStemPlaybackStorage     $playback Stockage de lecture des stems
     */
#[Route('/lyrics', name: 'app_song_lyricslab', methods: ['GET'])]
public function lyrics(
    Song $song,
    SongWorkflowState $workflow,
    Request $request,
    SongTimelineEventRepository $timeline,
    UserSongStemMixRepository $mixes,
    SongStemPlaybackStorage $playback,
): Response {
    $user=$this->requireEditor($song);
    if (!$workflow->forSong($song)['can_lyrics']) {
        $this->addFlash('error','Les accords doivent être terminés avant les paroles.');
        return $this->redirectToRoute('app_song_analysis_lab',['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
    }

    $chords=array_map(static fn(SongTimelineEvent $event):array=>[
        'id'=>$event->getId(),'start_ms'=>$event->getStartMs(),'end_ms'=>$event->getEndMs(),
        'measure_index'=>$event->getMeasureIndex(),'beat_index'=>$event->getBeatIndex(),
        'original'=>$event->getOriginalValue(),'override'=>$event->getOverrideValue(),'effective'=>$event->getEffectiveValue(),
    ],$timeline->findChordEventsForProfile($song,$song->getChordAnalysisLevel()));

    $lyrics=array_map(static fn(SongTimelineEvent $event):array=>[
        'id'=>$event->getId(),'start_ms'=>$event->getStartMs(),'end_ms'=>$event->getEndMs(),
        'measure_index'=>$event->getMeasureIndex(),'beat_index'=>$event->getBeatIndex(),
        'original'=>$event->getOriginalValue(),'override'=>$event->getOverrideValue(),'effective'=>$event->getEffectiveValue(),
        'payload'=>$event->getPayload(),
    ],$timeline->findForSongAndType($song,SongTimelineEvent::TYPE_LYRIC));

    return $this->render('song/lyricslab.html.twig',[
        'song'=>$song,
        'beat_events'=>array_map(static fn(SongTimelineEvent $event):array=>[
            'id'=>$event->getId(),'start_ms'=>$event->getStartMs(),'measure_index'=>$event->getMeasureIndex(),'beat_index'=>$event->getBeatIndex(),
        ],$timeline->findBeatEvents($song)),
        'chord_events'=>$chords,'lyric_events'=>$lyrics,
        'stem_mix_settings'=>$mixes->findForUserAndSong($user,$song)?->getSettings()??[],
        'playback_ready'=>$playback->isReady($song),
    ]);
}

    /**
     * POST /song/{id}/lab/lyrics/source (name: app_song_lyricslab_source)
     *
     * Enregistre le texte source des paroles du morceau (payload JSON 'text'
     * + jeton CSRF). Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (payload JSON text + jeton CSRF)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
#[Route('/lyrics/source', name: 'app_song_lyricslab_source', methods: ['POST'])]
public function saveLyricsSource(Song $song,Request $request,EntityManagerInterface $em): JsonResponse
{
    $this->requireEditor($song);$payload=$request->toArray();
    if(!$this->isCsrfTokenValid('song_lyricslab_source_'.$song->getId(),(string)($payload['_token']??'')))return $this->json(['error'=>'invalid_csrf'],Response::HTTP_FORBIDDEN);
    $song->setLyricsSourceText((string)($payload['text']??''));$em->flush();return $this->json(['ok'=>true]);
}

    /**
     * POST /song/{id}/lab/lyrics/analyze (name: app_song_lyricslab_analyze)
     *
     * Lance le job d'alignement des paroles (mode 'align') après avoir
     * éventuellement enregistré le texte source posté (jeton CSRF requis) ;
     * refuse si un job paroles est déjà en cours. Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (champ lyrics_source + jeton CSRF)
     * @param \App\Service\SongLyricsJobService $jobs Service de jobs de paroles (mise en file)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
#[Route('/lyrics/analyze', name: 'app_song_lyricslab_analyze', methods: ['POST'])]
public function analyzeLyrics(
    Song $song,
    Request $request,
    \App\Service\SongLyricsJobService $jobs,
    EntityManagerInterface $em,
): Response
{
    $user=$this->requireEditor($song);
    $postedText = (string) $request->request->get('lyrics_source', '');
    if ($postedText !== '') {
        $song->setLyricsSourceText($postedText);
        $em->flush();
    }
    if(!$this->isCsrfTokenValid('song_lyricslab_analyze_'.$song->getId(),(string)$request->request->get('_token')))throw $this->createAccessDeniedException();
    if(trim((string)$song->getLyricsSourceText())===''){
        $this->addFlash('error','Collez les paroles avant de lancer l’analyse.');
        return $this->redirectToRoute('app_song_lyricslab',['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
    }
    try {
        $jobs->queue($song, $user, 'align');
    } catch (\DomainException $error) {
        if (str_starts_with($error->getMessage(), 'lyrics_job_mode_conflict:')) {
            $activeMode = substr($error->getMessage(), strlen('lyrics_job_mode_conflict:'));
            $this->addFlash('error', sprintf(
                'Une tâche paroles est déjà en cours (%s). Attendez sa fin avant de lancer une autre opération.',
                $activeMode,
            ));
            return $this->redirectToRoute('app_song_lyricslab', ['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
        }
        throw $error;
    }
    return $this->redirectToRoute('app_song_lyricslab',['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
}


    /**
     * POST /song/{id}/lab/lyrics/extract (name: app_song_lyricslab_extract)
     *
     * Lance le job d'extraction des paroles depuis l'audio (mode 'extract',
     * jeton CSRF requis) ; refuse si un job paroles est déjà en cours.
     * Éditeur requis.
     *
     * @param Song                   $song    Morceau concerné (paramètre de route)
     * @param Request                $request Requête HTTP (jeton CSRF)
     * @param \App\Service\SongLyricsJobService $jobs Service de jobs de paroles (mise en file)
     */
#[Route('/lyrics/extract', name: 'app_song_lyricslab_extract', methods: ['POST'])]
public function extractLyrics(
    Song $song,
    Request $request,
    \App\Service\SongLyricsJobService $jobs,
): Response {
    $user = $this->requireEditor($song);

    if (!$this->isCsrfTokenValid(
        'song_lyricslab_extract_'.$song->getId(),
        (string) $request->request->get('_token'),
    )) {
        throw $this->createAccessDeniedException();
    }

    try {
        $jobs->queue($song, $user, 'extract');
    } catch (\DomainException $error) {
        if (str_starts_with($error->getMessage(), 'lyrics_job_mode_conflict:')) {
            $activeMode = substr($error->getMessage(), strlen('lyrics_job_mode_conflict:'));
            $this->addFlash('error', sprintf(
                'Une tâche paroles est déjà en cours (%s). Attendez sa fin avant de lancer l’extraction.',
                $activeMode,
            ));
            return $this->redirectToRoute('app_song_lyricslab', [
                '_locale' => $request->getLocale(),
                'id' => $song->getId(),
            ]);
        }
        throw $error;
    }

    return $this->redirectToRoute('app_song_lyricslab', [
        '_locale' => $request->getLocale(),
        'id' => $song->getId(),
    ]);
}

    /**
     * GET /song/{id}/lab/lyrics/status (name: app_song_lyricslab_status)
     *
     * Renvoie le statut du dernier job de paroles du morceau (statut,
     * progression, mode align/extract, tailles de texte) ou {"status": "none"}.
     * Éditeur requis.
     *
     * @param Song                   $song  Morceau concerné (paramètre de route)
     * @param \App\Service\SongLyricsJobService $jobs Service de jobs de paroles (dernier job)
     */
#[Route('/lyrics/status', name: 'app_song_lyricslab_status', methods: ['GET'])]
public function lyricsStatus(Song $song,\App\Service\SongLyricsJobService $jobs): JsonResponse
{
    $this->requireEditor($song);$job=$jobs->latest($song);
    if(!$job)return $this->json(['status'=>'none','progress'=>0]);
    $result = $job->getResultData() ?? [];
    return $this->json([
        'job_id' => $job->getId(),
        'status' => $job->getStatus()->value,
        'progress' => $job->getProgress(),
        'error' => $job->getErrorCode(),
        'mode' => (string) ($job->getRequestData()['mode'] ?? 'align'),
        'source_characters' => mb_strlen(trim((string) $song->getLyricsSourceText())),
        'result_characters' => (int) ($result['characters'] ?? 0),
        'recognized_words' => (int) ($result['recognized_words'] ?? 0),
    ]);
}

    /**
     * POST /song/{id}/lab/lyrics/word/{eventId} (name: app_song_lyricslab_word)
     *
     * Corrige manuellement le texte d'un mot (événement lyric) du morceau
     * (payload JSON 'text' limité à 80 caractères + jeton CSRF) ;
     * 404 si l'événement n'appartient pas au morceau, 422 si le texte est invalide.
     * Éditeur requis.
     *
     * @param Song                        $song    Morceau concerné (paramètre de route)
     * @param int                         $eventId Identifiant de l'événement lyric (paramètre de route)
     * @param Request                     $request Requête HTTP (payload JSON text + jeton CSRF)
     * @param SongTimelineEventRepository $timeline Repository des événements de timeline
     * @param EntityManagerInterface      $em      Entity manager Doctrine (flush)
     */
#[Route('/lyrics/word/{eventId}', name: 'app_song_lyricslab_word', requirements: ['eventId'=>'\\d+'], methods: ['POST'])]
public function saveLyricsWord(Song $song,int $eventId,Request $request,SongTimelineEventRepository $timeline,EntityManagerInterface $em): JsonResponse
{
    $this->requireEditor($song);$payload=$request->toArray();
    if(!$this->isCsrfTokenValid('song_lyricslab_word_'.$song->getId(),(string)($payload['_token']??'')))return $this->json(['error'=>'invalid_csrf'],Response::HTTP_FORBIDDEN);
    $event=$timeline->find($eventId);
    if(!$event instanceof SongTimelineEvent||$event->getSong()->getId()!==$song->getId()||$event->getEventType()!==SongTimelineEvent::TYPE_LYRIC)return $this->json(['error'=>'not_found'],Response::HTTP_NOT_FOUND);
    $text=trim((string)($payload['text']??''));
    if($text===''||mb_strlen($text)>80)return $this->json(['error'=>'invalid_text'],Response::HTTP_UNPROCESSABLE_ENTITY);
    $event->setOverrideValue($text);$em->flush();
    return $this->json(['ok'=>true,'override'=>$event->getOverrideValue(),'effective'=>$event->getEffectiveValue()]);
}

    /**
     * GET /song/{id}/lab/publication (name: app_song_publication_lab)
     *
     * Page de publication du morceau dans le lab ; exige que les paroles
     * soient terminées (workflow can_publish). Éditeur requis.
     *
     * @param Song              $song     Morceau concerné (paramètre de route converti par Doctrine)
     * @param SongWorkflowState $workflow Service d'état du workflow (can_publish)
     * @param Request           $request  Requête HTTP
     */
    #[Route('/publication', name: 'app_song_publication_lab', methods: ['GET'])]
    public function publication(Song $song, SongWorkflowState $workflow, Request $request): Response
    {
        $this->requireEditor($song);
        if (!$workflow->forSong($song)['can_publish']) {
            $this->addFlash('error','Les paroles doivent être terminées avant la publication.');
            return $this->redirectToRoute('app_song_analysis_lab',['_locale'=>$request->getLocale(),'id'=>$song->getId()]);
        }
        return $this->renderLab($song, 'publication');
    }

    private function renderLab(Song $song, string $lab): Response
    {
        return $this->render('song/lab_placeholder.html.twig', [
            'song' => $song,
            'lab' => $lab,
        ]);
    }

    private function requireEditor(Song $song): User
    {
        $user=$this->getUser();
        if(!$user instanceof User || !$this->songAccess->canEdit($song,$user,$this->isGranted('ROLE_ADMIN'))) throw $this->createAccessDeniedException();
        return $user;
    }
}
