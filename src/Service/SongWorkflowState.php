<?php

declare(strict_types=1);
namespace App\Service;
use App\Domain\Song\Song;
use App\Domain\Song\SongStatus;
use App\Domain\Song\SongTimelineEvent;
use App\Domain\Song\SongTimelineEventRepository;
/**
 * Calcule l'état d'avancement du workflow d'un morceau (import → stems →
 * accords → paroles → publication) à partir de l'audio importé, des stems et
 * de la timeline, ainsi que l'étape suivante proposée.
 *
 * Dépendances clés : SongStemStorage, SongTimelineEventRepository.
 */
final class SongWorkflowState
{
    /**
     * @param SongStemStorage $stems Stockage des stems.
     * @param SongTimelineEventRepository $timeline Dépôt des événements de timeline.
     */
    public function __construct(private readonly SongStemStorage $stems, private readonly SongTimelineEventRepository $timeline) {}
    /**
     * Retourne l'état du workflow du morceau et l'étape suivante.
     *
     * @param Song $song Morceau concerné.
     * @return array Indicateurs (imported, stems_ready, chords_ready,
     *               lyrics_ready, published), capacités (can_stems, can_chords,
     *               can_lyrics, can_publish) et prochaine étape (next).
     */
    public function forSong(Song $song): array
    {
        $imported=(bool)($song->getAudioStoragePath() && $song->getAudioSha256());
        $stemsReady=$imported && $this->stems->hasCompleteStems($song);
        $chordsReady=$stemsReady && count($this->timeline->findChordEvents($song))>0;
        $lyricsReady=$chordsReady && count($this->timeline->findForSongAndType($song,SongTimelineEvent::TYPE_LYRIC))>0;
        $published=$lyricsReady && $song->getStatus()===SongStatus::Published;
        return ['imported'=>$imported,'stems_ready'=>$stemsReady,'chords_ready'=>$chordsReady,'lyrics_ready'=>$lyricsReady,'published'=>$published,'can_stems'=>$imported,'can_chords'=>$stemsReady,'can_lyrics'=>$chordsReady,'can_publish'=>$lyricsReady,'next'=>!$imported?'import':(!$stemsReady?'stems':(!$chordsReady?'chords':(!$lyricsReady?'lyrics':(!$published?'publication':'done'))))];
    }
}
