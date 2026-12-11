<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Song\Song;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage disque des stems sous var/storage/stems/song-<id>/<sha256> :
 * chemins (progression, log, source audio, stems du run courant via
 * current.json), manifeste, présence d'un set de stems complet, ménage des
 * anciens hashes audio et suppression par morceau.
 *
 * Dépendances clés : projectDir (kernel.project_dir).
 */
final class SongStemStorage
{
    public const STEMS = ['lead_vocals',
        'backing_vocals',
        'drums',
        'bass',
        'guitar',
        'piano',
        'other',
    ];

    /**
     * @param string $projectDir Répertoire racine du projet.
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {}

    /**
     * Racine de stockage des stems du morceau (sans création de répertoire).
     *
     * @param Song $song Morceau concerné.
     * @return string
     * @throws \RuntimeException Si le hash audio source est invalide.
     */
    public function storageRoot(Song $song): string
    {
        $hash = $song->getAudioSha256();
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            throw new \RuntimeException('Song has no valid source audio hash.');
        }

        return $this->projectDir
            . DIRECTORY_SEPARATOR . 'var'
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'stems'
            . DIRECTORY_SEPARATOR . 'song-' . (int) $song->getId()
            . DIRECTORY_SEPARATOR . $hash;
    }

    /**
     * Chemin du fichier de progression de la séparation en stems.
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function progressPath(Song $song): string
    {
        return $this->storageRoot($song) . DIRECTORY_SEPARATOR . 'progress.json';
    }

    /**
     * Chemin du journal du worker de séparation.
     *
     * @param Song $song Morceau concerné.
     * @return string
     */
    public function logPath(Song $song): string
    {
        return $this->storageRoot($song) . DIRECTORY_SEPARATOR . 'worker.log';
    }


    /**
     * Indique si un journal de worker non vide existe pour le morceau.
     *
     * @param Song $song Morceau concerné.
     * @return bool
     */
    public function logExists(Song $song): bool
    {
        $path = $this->logPath($song);

        return is_file($path) && filesize($path) > 0;
    }

    /**
     * Lit la fin du journal du worker (60 Ko par défaut, borné entre 4 Ko et
     * 250 Ko).
     *
     * @param Song $song Morceau concerné.
     * @param int $maxBytes Taille maximale lue.
     * @return string Contenu lu, chaîne vide si absent.
     */
    public function readLogTail(Song $song, int $maxBytes = 60000): string
    {
        $path = $this->logPath($song);
        if (!is_file($path)) {
            return '';
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return '';
        }

        $maxBytes = max(4096, min(250000, $maxBytes));
        $offset = max(0, $size - $maxBytes);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }

        try {
            if ($offset > 0) {
                fseek($handle, $offset);
                fgets($handle);
            }

            $content = stream_get_contents($handle);

            return is_string($content) ? $content : '';
        } finally {
            fclose($handle);
        }
    }

    /**
     * Chemin absolu de l'audio source importé du morceau.
     *
     * @param Song $song Morceau concerné.
     * @return string
     * @throws \RuntimeException Si aucun audio source n'est persisté.
     */
    public function sourcePath(Song $song): string
    {
        $relative = trim((string) $song->getAudioStoragePath());
        if ($relative === '') {
            throw new \RuntimeException('Song has no persisted source audio.');
        }

        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);

        return $this->projectDir . DIRECTORY_SEPARATOR . ltrim($normalized, DIRECTORY_SEPARATOR);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function manifest(Song $song): ?array
    {
        $runDir = $this->currentRunDirectory($song);
        if ($runDir === null) {
            return null;
        }

        $path = $runDir . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($path)) {
            return null;
        }

        $payload = json_decode((string) file_get_contents($path), true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function progress(Song $song): ?array
    {
        $path = $this->progressPath($song);
        if (!is_file($path)) {
            return null;
        }

        $payload = json_decode((string) file_get_contents($path), true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * Chemin du fichier stem (.wav) du run courant, s'il existe et est non vide.
     *
     * @param Song $song Morceau concerné.
     * @param string $name Nom du stem (voir STEMS).
     * @return string|null
     */
    public function stemPath(Song $song, string $name): ?string
    {
        if (!in_array($name, self::STEMS, true)) {
            return null;
        }

        $runDir = $this->currentRunDirectory($song);
        if ($runDir === null) {
            return null;
        }

        $path = $runDir . DIRECTORY_SEPARATOR . $name . '.wav';

        return is_file($path) && filesize($path) > 0 ? $path : null;
    }

    /**
     * Indique si tous les stems du run courant sont présents (manifeste valide
     * requis).
     *
     * @param Song $song Morceau concerné.
     * @return bool
     */
    public function hasCompleteStems(Song $song): bool
    {
        $manifest = $this->manifest($song);
        if (!is_array($manifest)) {
            return false;
        }

        foreach (self::STEMS as $stem) {
            if ($this->stemPath($song, $stem) === null) {
                return false;
            }
        }

        return true;
    }


    /**
     * Supprime les répertoires de stems des anciens hashes audio du morceau,
     * en ne conservant que le hash courant.
     *
     * @param Song $song Morceau concerné.
     * @return void
     */
    public function pruneOtherAudioHashes(Song $song): void
    {
        $currentHash = (string) $song->getAudioSha256();
        if (!preg_match('/^[a-f0-9]{64}$/', $currentHash)) {
            return;
        }

        $songDir = $this->projectDir
            . DIRECTORY_SEPARATOR . 'var'
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'stems'
            . DIRECTORY_SEPARATOR . 'song-' . (int) $song->getId();

        if (!is_dir($songDir)) {
            return;
        }

        foreach (new \DirectoryIterator($songDir) as $item) {
            if ($item->isDot() || !$item->isDir()) {
                continue;
            }

            if ($item->getFilename() !== $currentHash) {
                $this->removeDirectory($item->getPathname());
            }
        }
    }

    /**
     * Supprime récursivement tous les stems d'un morceau.
     *
     * @param Song $song Morceau concerné.
     * @return void
     */
    public function deleteForSong(Song $song): void
    {
        $songDir = $this->projectDir
            . DIRECTORY_SEPARATOR . 'var'
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'stems'
            . DIRECTORY_SEPARATOR . 'song-' . (int) $song->getId();

        $this->removeDirectory($songDir);
    }

    private function currentRunDirectory(Song $song): ?string
    {
        $root = $this->storageRoot($song);
        $pointer = $root . DIRECTORY_SEPARATOR . 'current.json';

        if (!is_file($pointer)) {
            return null;
        }

        $payload = json_decode((string) file_get_contents($pointer), true);
        $run = is_array($payload) ? trim((string) ($payload['run'] ?? '')) : '';

        if (!preg_match('/^run-[A-Za-z0-9]+$/', $run)) {
            return null;
        }

        $runDir = $root . DIRECTORY_SEPARATOR . 'runs' . DIRECTORY_SEPARATOR . $run;

        return is_dir($runDir) ? $runDir : null;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
