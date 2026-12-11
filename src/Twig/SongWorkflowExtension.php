<?php

declare(strict_types=1);
namespace App\Twig;
use App\Domain\Song\Song;
use App\Service\SongWorkflowState;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
/**
 * Extension Twig exposant l'état du workflow d'une chanson.
 *
 * Rôle : enregistre la fonction Twig « song_workflow » qui délègue à
 * SongWorkflowState::forSong() pour retourner, dans les templates, le tableau
 * décrivant l'état du workflow de publication d'une Song donnée.
 *
 * Usage dans un template : {{ song_workflow(song) }}
 */
final class SongWorkflowExtension extends AbstractExtension
{
    public function __construct(private readonly SongWorkflowState $workflow) {}
    public function getFunctions(): array { return [new TwigFunction('song_workflow',[$this,'workflow'])]; }
    public function workflow(Song $song): array { return $this->workflow->forSong($song); }
}
