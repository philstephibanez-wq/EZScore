<?php

declare(strict_types=1);

namespace App\Domain\Song;

/**
 * États du cycle de vie d'un morceau : imported, analyzed, editing, published (colonne status de songs).
 */
enum SongStatus: string
{
    case Imported = 'imported';
    case Analyzed = 'analyzed';
    case Editing = 'editing';
    case Published = 'published';
}
