<?php

declare(strict_types=1);

namespace App\Service\Exception;

/**
 * Exception levée lorsqu'un e-mail d'activation ne peut pas être envoyé :
 * transport de messagerie non configuré (null:// interdit) ou échec de
 * livraison.
 */
final class ActivationMailException extends \RuntimeException
{
}
