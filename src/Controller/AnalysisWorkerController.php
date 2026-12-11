<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Analysis\AnalysisJob;
use App\Service\AnalysisJobManager;
use App\Service\AnalysisPayloadContract;
use App\Service\AnalysisWorkerTokenGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API interne pour le worker d'analyse headless (préfixe /internal/analysis).
 *
 * Endpoints JSON consommés par le worker d'analyse : réclame du prochain
 * job en file, consultation du statut d'un job, mise à jour de la
 * progression, complétion (avec validation du contrat de résultat) et
 * échec. Toutes les routes sont protégées par AnalysisWorkerTokenGuard.
 *
 * Dépendances clés : AnalysisWorkerTokenGuard, AnalysisJobManager,
 * AnalysisPayloadContract (contrat/validation des payloads).
 *
 * Routes principales : POST /internal/analysis/jobs/claim,
 * GET /jobs/{id}, POST /jobs/{id}/progress|complete|fail.
 */
#[Route('/internal/analysis')]
final class AnalysisWorkerController extends AbstractController
{
    public function __construct(
        private readonly AnalysisWorkerTokenGuard $guard,
        private readonly AnalysisJobManager $jobs,
        private readonly AnalysisPayloadContract $contract,
    ) {
    }

    /**
     * POST /internal/analysis/jobs/claim (name: internal_analysis_job_claim)
     *
     * Réclame le prochain job en file d'attente et renvoie le payload
     * normalisé par AnalysisPayloadContract. Renvoie 204 si aucun job n'est
     * disponible.
     *
     * @param Request $request Requête HTTP (protégée par jeton worker)
     */
    #[Route('/jobs/claim', name: 'internal_analysis_job_claim', methods: ['POST'])]
    public function claim(Request $request): Response
    {
        $this->guard->assertAuthorized($request);

        $job = $this->jobs->claimNextQueued();
        if (!$job instanceof AnalysisJob) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return $this->json($this->contract->workerPayload($job));
    }

    /**
     * GET /internal/analysis/jobs/{id} (name: internal_analysis_job_status)
     *
     * Renvoie le statut complet d'un job d'analyse : type, statut,
     * progression, code d'erreur et date de mise à jour.
     *
     * @param AnalysisJob $job     Job consulté (paramètre de route converti par Doctrine)
     * @param Request     $request Requête HTTP (protégée par jeton worker)
     */
    #[Route('/jobs/{id}', name: 'internal_analysis_job_status', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function status(AnalysisJob $job, Request $request): JsonResponse
    {
        $this->guard->assertAuthorized($request);

        return $this->json([
            'schema_version' => AnalysisPayloadContract::SCHEMA_VERSION,
            'job_id' => $job->getId(),
            'song_id' => $job->getSong()->getId(),
            'kind' => $job->getKind(),
            'status' => $job->getStatus()->value,
            'progress' => $job->getProgress(),
            'error_code' => $job->getErrorCode(),
            'updated_at' => $job->getUpdatedAt()->format(DATE_ATOM),
        ]);
    }

    /**
     * POST /internal/analysis/jobs/{id}/progress (name: internal_analysis_job_progress)
     *
     * Met à jour la progression (0..100) d'un job ; 422 si la valeur est
     * invalide, 409 en cas de conflit d'état.
     *
     * @param AnalysisJob $job     Job ciblé (paramètre de route)
     * @param Request     $request Requête HTTP (payload JSON avec le champ progress)
     */
    #[Route('/jobs/{id}/progress', name: 'internal_analysis_job_progress', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function progress(AnalysisJob $job, Request $request): JsonResponse
    {
        $this->guard->assertAuthorized($request);

        try {
            $payload = $request->toArray();
            $progress = filter_var(
                $payload['progress'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 100]],
            );

            if ($progress === false) {
                throw new \InvalidArgumentException('progress must be an integer between 0 and 100.');
            }

            $this->jobs->updateProgress($job, $progress);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'job_id' => $job->getId(),
            'status' => $job->getStatus()->value,
            'progress' => $job->getProgress(),
        ]);
    }

    /**
     * POST /internal/analysis/jobs/{id}/complete (name: internal_analysis_job_complete)
     *
     * Termine un job après validation du résultat soumis (contrat
     * AnalysisPayloadContract) ; 422 si le payload est invalide, 409 en cas
     * de conflit d'état.
     *
     * @param AnalysisJob $job     Job à terminer (paramètre de route)
     * @param Request     $request Requête HTTP (payload JSON du résultat à valider)
     */
    #[Route('/jobs/{id}/complete', name: 'internal_analysis_job_complete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function complete(AnalysisJob $job, Request $request): JsonResponse
    {
        $this->guard->assertAuthorized($request);

        try {
            $result = $this->contract->validateResult($request->toArray(), $job);
            $this->jobs->complete($job, $result);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'job_id' => $job->getId(),
            'status' => $job->getStatus()->value,
            'progress' => $job->getProgress(),
        ]);
    }

    /**
     * POST /internal/analysis/jobs/{id}/fail (name: internal_analysis_job_fail)
     *
     * Marque un job comme « failed » avec le code d'erreur fourni dans le
     * payload (error_code obligatoire) ; 422 si absent, 409 en cas de conflit.
     *
     * @param AnalysisJob $job     Job à faire échouer (paramètre de route)
     * @param Request     $request Requête HTTP (payload JSON avec le champ error_code)
     */
    #[Route('/jobs/{id}/fail', name: 'internal_analysis_job_fail', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function fail(AnalysisJob $job, Request $request): JsonResponse
    {
        $this->guard->assertAuthorized($request);

        try {
            $payload = $request->toArray();
            $errorCode = trim((string) ($payload['error_code'] ?? ''));

            if ($errorCode === '') {
                throw new \InvalidArgumentException('error_code is required.');
            }

            $this->jobs->fail($job, $errorCode);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'job_id' => $job->getId(),
            'status' => $job->getStatus()->value,
            'error_code' => $job->getErrorCode(),
        ]);
    }
}
