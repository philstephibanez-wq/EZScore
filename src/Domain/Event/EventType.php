<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * Types d'événements ; pour l'instant uniquement des sessions karaoké.
 */
enum EventType: string
{
    case Session = 'session';
}
