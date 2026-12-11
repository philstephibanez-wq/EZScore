<?php

declare(strict_types=1);

namespace App\Domain\Playlist;

/**
 * États du cycle de vie d'une invitation de playlist (colonne status).
 */
enum PlaylistInvitationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
}
