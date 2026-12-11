<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\User\UserRepository;
use App\Service\RegistrationMailer;
use App\Service\RegistrationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Service\Exception\ActivationMailException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Inscription publique et activation de compte.
 *
 * Inscription d'un nouvel utilisateur (création du compte, envoi de
 * l'e-mail d'activation), page d'attente après inscription, renvoi de
 * l'e-mail d'activation et activation du compte via le jeton reçu par
 * e-mail. Si aucun compte n'existe, redirection vers la première
 * exécution (app_first_run).
 *
 * Dépendances clés : UserRepository, RegistrationService, RegistrationMailer,
 * TranslatorInterface.
 *
 * Routes principales : GET|POST /register (app_register),
 * GET /registration/pending, POST /activation/resend, GET /activate/{token}.
 */
final class RegistrationController extends AbstractController
{
    /**
     * GET|POST /register (name: app_register)
     *
     * GET : affiche le formulaire d'inscription. POST : valide le jeton
     * CSRF, le nom, l'e-mail (unique), le mot de passe (10 caractères min)
     * et sa confirmation, crée le compte via RegistrationService puis envoie
     * l'e-mail d'activation. Redirige vers app_first_run si la base est vide,
     * vers le tableau de bord si déjà connecté.
     *
     * @param Request             $request      Requête HTTP (formulaire + jeton CSRF)
     * @param UserRepository      $users        Repository des utilisateurs (base vide, unicité e-mail)
     * @param RegistrationService $registration Service d'inscription
     * @param RegistrationMailer  $mailer       Envoi de l'e-mail d'activation
     * @param TranslatorInterface $translator   Traducteur des messages flash
     */
    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(
        Request $request,
        UserRepository $users,
        RegistrationService $registration,
        RegistrationMailer $mailer,
        TranslatorInterface $translator,
    ): Response {
        if ($users->countAll() === 0) {
            return $this->redirectToRoute('app_first_run');
        }

        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        // R38.14 PUBLIC DEVELOPMENT MODE: public registrations are temporarily closed.
        $this->addFlash('info', $request->getLocale() === 'en'
            ? 'Registrations will open soon.'
            : 'Les inscriptions ouvriront prochainement.');
        return $this->redirectToRoute('app_login', ['_locale' => $request->getLocale()]);

        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('register', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $name = trim((string) $request->request->get('display_name'));
            $email = mb_strtolower(trim((string) $request->request->get('email')));
            $password = (string) $request->request->get('password');
            $confirm = (string) $request->request->get('confirm_password');

            if ($name === '') {
                $errors[] = 'registration.error.name';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'registration.error.email';
            }
            if ($users->findOneBy(['email' => $email]) !== null) {
                $errors[] = 'registration.error.email_used';
            }
            if (mb_strlen($password) < 10) {
                $errors[] = 'registration.error.password_length';
            }
            if ($password !== $confirm) {
                $errors[] = 'registration.error.password_match';
            }

            if ($errors === []) {
                try {
                    $result = $registration->register(
                        $name,
                        $email,
                        $password,
                        $request->getLocale(),
                    );
                } catch (\DomainException $exception) {
                    $errors[] = $exception->getMessage();
                    $result = null;
                }

                if ($result !== null) {
                    try {
                        $mailer->sendActivation($result['user'], $result['token']);
                        $this->addFlash(
                            'success',
                            $translator->trans(
                                'registration.activation_sent',
                                [],
                                'registration',
                                $request->getLocale(),
                            ),
                        );
                    } catch (ActivationMailException) {
                        $this->addFlash(
                            'error',
                            $translator->trans(
                                'registration.activation_delivery_failed',
                                [],
                                'registration',
                                $request->getLocale(),
                            ),
                        );
                    }

                    return $this->redirectToRoute('app_registration_pending');
                }
            }
        }

        return $this->render('auth/register.html.twig', [
            'errors' => $errors,
        ]);
    }

    /**
     * GET /registration/pending (name: app_registration_pending)
     *
     * Page d'information affichée après l'inscription : le compte doit être
     * activé via le lien reçu par e-mail.
     */
    #[Route('/registration/pending', name: 'app_registration_pending', methods: ['GET'])]
    public function pending(): Response
    {
        return $this->render('auth/registration_pending.html.twig');
    }

    /**
     * POST /activation/resend (name: app_registration_resend)
     *
     * Renouvelle le jeton d'activation pour une adresse e-mail donnée et
     * renvoie l'e-mail d'activation (jeton CSRF requis). Réponse générique
     * dans tous les cas pour ne pas divulguer l'existence d'un compte.
     *
     * @param Request             $request      Requête HTTP (champ email + jeton CSRF)
     * @param RegistrationService $registration Service de renouvellement du jeton d'activation
     * @param RegistrationMailer  $mailer       Envoi de l'e-mail d'activation
     * @param TranslatorInterface $translator   Traducteur des messages flash
     */
    #[Route('/activation/resend', name: 'app_registration_resend', methods: ['POST'])]
    public function resend(
        Request $request,
        RegistrationService $registration,
        RegistrationMailer $mailer,
        TranslatorInterface $translator,
    ): Response {
        if (!$this->isCsrfTokenValid('resend_activation', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $email = mb_strtolower(trim((string) $request->request->get('email')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $result = $registration->renewActivationForEmail($email);

            if ($result !== null) {
                try {
                    $mailer->sendActivation($result['user'], $result['token']);
                } catch (ActivationMailException) {
                    $this->addFlash(
                        'error',
                        $translator->trans(
                            'registration.activation_delivery_failed',
                            [],
                            'registration',
                            $request->getLocale(),
                        ),
                    );

                    return $this->redirectToRoute('app_registration_pending');
                }
            }
        }

        $this->addFlash(
            'success',
            $translator->trans(
                'registration.resend_generic',
                [],
                'registration',
                $request->getLocale(),
            ),
        );

        return $this->redirectToRoute('app_registration_pending');
    }

    #[Route(
        '/activate/{token}',
        name: 'app_registration_activate',
        requirements: ['token' => '[a-f0-9]{64}'],
        methods: ['GET'],
    )]
    /**
     * GET /activate/{token} (name: app_registration_activate)
     *
     * Active le compte associé au jeton d'activation (64 caractères
     * hexadécimaux) reçu par e-mail ; redirige vers la connexion en cas de
     * succès, ou vers la page d'attente avec une erreur sinon.
     *
     * @param string              $token        Jeton d'activation (paramètre de route)
     * @param RegistrationService $registration Service d'activation du compte
     * @param TranslatorInterface $translator   Traducteur des messages flash
     * @param Request             $request      Requête HTTP (locale)
     */
    public function activate(
        string $token,
        RegistrationService $registration,
        TranslatorInterface $translator,
        Request $request,
    ): Response {
        $user = $registration->activate($token);

        if ($user === null) {
            $this->addFlash(
                'error',
                $translator->trans(
                    'registration.activation_invalid',
                    [],
                    'registration',
                    $request->getLocale(),
                ),
            );

            return $this->redirectToRoute('app_registration_pending');
        }

        $this->addFlash(
            'success',
            $translator->trans(
                'registration.activated',
                [],
                'registration',
                $user->getLocale(),
            ),
        );

        return $this->redirectToRoute('app_login');
    }
}
