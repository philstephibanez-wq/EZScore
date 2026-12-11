<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Changement de locale de l'application.
 *
 * Enregistre la locale demandée en session (et sur le compte de
 * l'utilisateur connecté), puis redirige vers la page d'origine (referer)
 * avec le préfixe de locale réécrit, ou vers le catalogue public.
 *
 * Dépendances clés : EntityManagerInterface (locale persistée de
 * l'utilisateur), paramètre app.supported_locales.
 *
 * Route principale : POST /locale/{locale} (app_locale).
 */
final class LocaleController extends AbstractController
{
    /**
     * POST /locale/{locale} (name: app_locale)
     *
     * Change la locale active (jeton CSRF requis, locale parmi
     * app.supported_locales) : mise à jour de la session, de l'utilisateur
     * connecté, puis redirection vers le referer localisé ou le catalogue.
     *
     * @param string                 $locale           Locale demandée (fr/en, paramètre de route)
     * @param Request                $request          Requête HTTP (jeton CSRF + en-tête referer)
     * @param EntityManagerInterface $em               Entity manager Doctrine (locale de l'utilisateur)
     * @param array                  $supportedLocales Locales supportées (paramètre app.supported_locales)
     */
    #[Route('/locale/{locale}', name: 'app_locale', methods: ['POST'])]
    public function change(
        string $locale,
        Request $request,
        EntityManagerInterface $em,
        #[Autowire('%app.supported_locales%')]
        array $supportedLocales,
    ): RedirectResponse {
        if (!in_array($locale, $supportedLocales, true)) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('locale', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $request->getSession()->set('_locale', $locale);

        $user = $this->getUser();
        if ($user instanceof User) {
            $user->setLocale($locale);
            $em->flush();
        }

        $referer = (string) $request->headers->get('referer', '');
        $path = parse_url($referer, PHP_URL_PATH);
        $query = parse_url($referer, PHP_URL_QUERY);

        if (is_string($path) && $path !== '') {
            $count = 0;
            $localizedPath = preg_replace(
                '#^/(fr|en)(?=/|$)#',
                '/'.$locale,
                $path,
                1,
                $count,
            );

            if ($count === 1 && is_string($localizedPath)) {
                return new RedirectResponse(
                    $localizedPath.(is_string($query) && $query !== '' ? '?'.$query : ''),
                );
            }
        }

        // Public catalog is the landing page for everyone, including anonymous visitors.
        return $this->redirectToRoute('app_catalog', ['_locale' => $locale]);
    }
}
