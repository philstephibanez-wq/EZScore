<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Profil de l'utilisateur connecté.
 *
 * Page des préférences du compte : locale d'affichage et notification des
 * nouveaux morceaux (jeton CSRF requis en POST). La locale est aussi
 * écrite en session.
 *
 * Dépendances clés : EntityManagerInterface (persistance des préférences).
 *
 * Route principale : GET|POST /profile (app_profile).
 */
final class ProfileController extends AbstractController
{
    /**
     * GET|POST /profile (name: app_profile)
     *
     * GET : affiche le formulaire des préférences (locales supportées).
     * POST : enregistre la locale (parmi User::SUPPORTED_LOCALES) et la
     * préférence de notification des nouveaux morceaux, met à jour la
     * session, puis redirige vers le profil.
     *
     * @param Request                $request Requête HTTP (formulaire + jeton CSRF)
     * @param EntityManagerInterface $em      Entity manager Doctrine (flush)
     */
    #[Route('/profile', name: 'app_profile', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('profile_preferences', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $locale = (string) $request->request->get('locale', '');
            if (!in_array($locale, User::SUPPORTED_LOCALES, true)) {
                throw new \InvalidArgumentException(sprintf('Unsupported locale "%s".', $locale));
            }

            $user
                ->setLocale($locale)
                ->setNotifyNewSongs($request->request->getBoolean('notify_new_songs'));

            $request->getSession()->set('_locale', $locale);
            $em->flush();

            $this->addFlash('success', 'profile.saved');
            return $this->redirectToRoute('app_profile', ['_locale' => $locale]);
        }

        return $this->render('profile/index.html.twig', [
            'supported_locales' => User::SUPPORTED_LOCALES,
        ]);
    }
}
