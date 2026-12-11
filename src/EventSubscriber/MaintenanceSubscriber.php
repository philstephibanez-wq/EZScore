<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Mode maintenance intégré : si var/maintenance.on existe, toute requête reçoit
 * la page de maintenance (templates/maintenance/index.html.twig) en 503.
 * Le site reste servi par le même FrankenPHP — aucun swap de serveur.
 *
 * Événement écouté : KernelEvents::REQUEST, priorité 1024 (tout premier,
 * avant sécurité et routage métier).
 *
 * Rôle : si le drapeau var/maintenance.{local|prod}.on existe selon l'hôte
 * (127.0.0.1/localhost ou domaine public), répond 503 avec la page de
 * maintenance et les en-têtes Retry-After: 120 / Cache-Control: noindex,
 * no-store. Les requêtes /health restent toujours servies pour le monitoring.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
final class MaintenanceSubscriber
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    )
    {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        // Le mode maintenance est attaché à UN seul mode à la fois :
        // local (127.0.0.1/localhost) ou prod (domaine public), jamais les deux.
        $host = strtolower($event->getRequest()->getHost());
        $isLocal = in_array($host, ['127.0.0.1', 'localhost'], true) || str_ends_with($host, '.localhost');
        $flag = $this->projectDir . '/var/maintenance.' . ($isLocal ? 'local' : 'prod') . '.on';
        if (!is_file($flag)) {
            return;
        }
        // Laisser passer la santé pour le monitoring
        if (str_starts_with($event->getRequest()->getPathInfo(), '/health')) {
            return;
        }
        $html = $this->twig->render('maintenance/index.html.twig');
        $response = new Response($html, Response::HTTP_SERVICE_UNAVAILABLE);
        $response->headers->set('Retry-After', '120');
        $response->headers->set('Cache-Control', 'noindex, no-store');
        $event->setResponse($response);
    }
}
