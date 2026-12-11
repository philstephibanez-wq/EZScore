<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page d'accueil publique de l'application.
 *
 * Redirige la racine localisée (/fr, /en) et l'ancienne URL du tableau
 * de bord (/dashboard) vers le catalogue, désormais page d'accueil.
 *
 * Routes principales : GET '' (app_localized_home), GET /dashboard (app_dashboard).
 */
final class HomeController extends AbstractController
{
    /**
     * Localized public landing page: /fr and /en.
     */
    #[Route('', name: 'app_localized_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute('app_catalog');
    }

    /**
     * Backward-compatible dashboard URL.
     * The catalog is now the application home page.
     */
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function dashboard(): Response
    {
        return $this->redirectToRoute('app_catalog');
    }
}
