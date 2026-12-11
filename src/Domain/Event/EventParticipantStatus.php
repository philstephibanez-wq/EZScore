<?php
declare(strict_types=1);

namespace App\Domain\Event;

/**
 * Statuts de réponse possibles d'un participant à un événement (RSVP).
 */
enum EventParticipantStatus: string
{
    case Invited = 'invited';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Maybe = 'maybe';
}
