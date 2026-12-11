<?php
declare(strict_types=1);
namespace App\Service;
use App\Domain\Song\Song;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage disque des artefacts LyricsLab sous
 * var/storage/lyrics/song-<id>/<sha256> (progress.json, result.json,
 * lyrics.txt).
 *
 * Dépendances clés : SongStemStorage, projectDir (kernel.project_dir).
 */
final class LyricsTimelineStorage
{
    /**
     * @param SongStemStorage $stems Stockage des stems (chemin de la source audio).
     * @param string $projectDir Répertoire racine du projet.
     */
    public function __construct(
        private readonly SongStemStorage $stems,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {}

    /**
     * Retourne le répertoire de stockage LyricsLab du morceau, en le créant si
     * nécessaire.
     *
     * @param Song $song Morceau concerné.
     * @return string Chemin absolu du répertoire.
     * @throws \RuntimeException Si le hash audio est invalide ou le répertoire non créable.
     */
    public function storageRoot(Song $song): string
    {
        $hash=(string)$song->getAudioSha256();
        if(!preg_match('/^[a-f0-9]{64}$/',$hash))throw new \RuntimeException('Song has no valid audio hash.');
        $path=$this->projectDir.DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'lyrics'.DIRECTORY_SEPARATOR.'song-'.(int)$song->getId().DIRECTORY_SEPARATOR.$hash;
        if(!is_dir($path)&&!@mkdir($path,0775,true)&&!is_dir($path))throw new \RuntimeException('Unable to create LyricsLab storage.');
        return $path;
    }
    /**
     * Chemin du fichier de progression de l'analyse de paroles.
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function progressPath(Song $song): string{return $this->storageRoot($song).DIRECTORY_SEPARATOR.'progress.json';}
    /**
     * Chemin du fichier de résultat de l'analyse de paroles.
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function resultPath(Song $song): string{return $this->storageRoot($song).DIRECTORY_SEPARATOR.'result.json';}
    /**
     * Chemin du fichier de paroles soumis à l'analyse.
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function lyricsPath(Song $song): string{return $this->storageRoot($song).DIRECTORY_SEPARATOR.'lyrics.txt';}
    /**
     * Chemin de l'audio source du morceau (délégué au stockage des stems).
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function sourcePath(Song $song): string{return $this->stems->sourcePath($song);}
    /**
     * Écrit le texte des paroles dans le répertoire de stockage du morceau.
     *
     * @param Song $song Morceau concerné.
     * @param string $lyrics Texte des paroles.
     * @return string Chemin du fichier écrit.
     */
    public function writeLyrics(Song $song,string $lyrics): string{$p=$this->lyricsPath($song);file_put_contents($p,$lyrics);return $p;}
    /**
     * Lit et valide le résultat JSON de l'analyse de paroles.
     *
     * @param Song $song Morceau concerné.
     * @return array Payload du résultat (ok=true).
     * @throws \RuntimeException Si le fichier est absent ou invalide.
     */
    public function readResult(Song $song): array
    {
        $p=$this->resultPath($song);
        if(!is_file($p))throw new \RuntimeException('Lyrics analysis result is missing.');
        $data=json_decode((string)file_get_contents($p),true);
        if(!is_array($data)||($data['ok']??false)!==true)throw new \RuntimeException('Lyrics analysis result is invalid.');
        return $data;
    }
}
