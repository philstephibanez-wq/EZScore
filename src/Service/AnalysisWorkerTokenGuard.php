<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Garde d'authentification par jeton partagé (variable ANALYSIS_WORKER_TOKEN)
 * pour l'API interne du worker d'analyse. Le jeton peut être transmis via
 * l'en-tête X-EZScore-Analysis-Token ou un Authorization: Bearer.
 */
final class AnalysisWorkerTokenGuard
{
    /**
     * Vérifie que la requête porte un jeton worker valide (comparaison à temps
     * constant).
     *
     * @param Request $request Requête HTTP entrante.
     * @return void
     * @throws ServiceUnavailableHttpException Si aucun jeton n'est configuré côté serveur.
     * @throws AccessDeniedHttpException Si le jeton fourni est absent ou invalide.
     */
    public function assertAuthorized(Request $request): void
    {
        $expected = trim((string) (
            $_SERVER['ANALYSIS_WORKER_TOKEN']
            ?? $_ENV['ANALYSIS_WORKER_TOKEN']
            ?? ''
        ));

        if ($expected === '') {
            throw new ServiceUnavailableHttpException(
                null,
                'Analysis worker API is not configured.',
            );
        }

        $provided = trim((string) $request->headers->get('X-EZScore-Analysis-Token', ''));

        if ($provided === '') {
            $authorization = trim((string) $request->headers->get('Authorization', ''));
            if (str_starts_with($authorization, 'Bearer ')) {
                $provided = trim(substr($authorization, 7));
            }
        }

        if ($provided === '' || !hash_equals($expected, $provided)) {
            throw new AccessDeniedHttpException('Invalid analysis worker token.');
        }
    }
}
