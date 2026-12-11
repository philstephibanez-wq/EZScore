<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AnalysisCapabilityState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Statut public du worker d'analyse (contrôleur invocable).
 *
 * Expose l'état des capacités d'analyse (disponibilité du worker) en
 * JSON, réservé aux utilisateurs authentifiés ayant le rôle ROLE_EDITOR.
 *
 * Dépendances clés : AnalysisCapabilityState (état des capacités d'analyse).
 *
 * Route principale : GET /analysis/worker/status (app_analysis_worker_status).
 */
final class AnalysisWorkerStatusController extends AbstractController
{
    /**
     * GET /analysis/worker/status (name: app_analysis_worker_status)
     *
     * Renvoie en JSON le statut public du worker d'analyse
     * (AnalysisCapabilityState::publicStatus). Accès réservé ROLE_EDITOR.
     *
     * @param AnalysisCapabilityState $state Service fournissant l'état des capacités d'analyse
     */
    #[Route('/analysis/worker/status', name: 'app_analysis_worker_status', methods: ['GET'])]
    public function __invoke(AnalysisCapabilityState $state): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_EDITOR');

        return $this->json($state->publicStatus());
    }
}
