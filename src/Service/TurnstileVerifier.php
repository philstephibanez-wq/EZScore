<?php
declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vérification des captchas Cloudflare Turnstile pour les formulaires publics
 * (siteverify), avec clés lues depuis l'environnement.
 *
 * Dépendances clés : HttpClientInterface.
 */
final class TurnstileVerifier
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * @param HttpClientInterface $http Client HTTP.
     */
    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /**
     * Clé publique Turnstile (TURNSTILE_SITE_KEY).
     *
     * @return string
     */
    public function siteKey(): string
    {
        return trim((string) ($_ENV['TURNSTILE_SITE_KEY'] ?? $_SERVER['TURNSTILE_SITE_KEY'] ?? ''));
    }

    /**
     * Indique si la vérification Turnstile est configurée (clés site et secrète
     * renseignées).
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->siteKey() !== '' && $this->secretKey() !== '';
    }

    /**
     * Vérifie un jeton Turnstile auprès de l'API Cloudflare.
     *
     * @param string $token Jeton fourni par le widget.
     * @param string|null $remoteIp Adresse IP du client (optionnelle).
     * @return bool true si le captcha est validé, false sinon (y compris en cas
     *              d'erreur réseau).
     */
    public function verify(string $token, ?string $remoteIp): bool
    {
        $secret = $this->secretKey();
        if ($secret === '' || trim($token) === '') {
            return false;
        }

        try {
            $body = [
                'secret' => $secret,
                'response' => trim($token),
            ];
            if (is_string($remoteIp) && $remoteIp !== '') {
                $body['remoteip'] = $remoteIp;
            }

            $response = $this->http->request('POST', self::VERIFY_URL, [
                'body' => $body,
                'timeout' => 5.0,
            ]);
            $data = $response->toArray(false);

            return ($data['success'] ?? false) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function secretKey(): string
    {
        return trim((string) ($_ENV['TURNSTILE_SECRET_KEY'] ?? $_SERVER['TURNSTILE_SECRET_KEY'] ?? ''));
    }
}
