<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * Kernel applicatif EZScore (Symfony, MicroKernelTrait).
 *
 * Rôle : personnalise les répertoires de cache et de logs afin de séparer
 * les instances « online » et « local » : si la variable d'environnement
 * EZSCORE_INSTANCE vaut online ou local, le cache est isolé sous
 * var/cache/<instance>/<env> et les logs sous var/log/<instance>, ce qui
 * permet de faire tourner les deux modes côte à côte sans collision.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        $instance = (string) (getenv('EZSCORE_INSTANCE') ?: '');
        if (!in_array($instance, ['online', 'local'], true)) {
            return parent::getCacheDir();
        }

        return $this->getProjectDir().'/var/cache/'.$instance.'/'.$this->environment;
    }

    public function getLogDir(): string
    {
        $instance = (string) (getenv('EZSCORE_INSTANCE') ?: '');
        if (!in_array($instance, ['online', 'local'], true)) {
            return parent::getLogDir();
        }

        return $this->getProjectDir().'/var/log/'.$instance;
    }
}
