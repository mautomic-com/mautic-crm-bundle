<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gets tokens from Google and Microsoft.
 */
class TokenClient
{
    /** Errors after which only a person can help, by signing in again */
    private const ENDED = ['invalid_grant', 'interaction_required', 'consent_required', 'login_required'];

    private const WRONG_APP = ['invalid_client', 'unauthorized_client'];

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function exchange(Provider $provider, App $app, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): Token
    {
        $answer = $this->request($provider, $app, [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'code_verifier' => $verifier,
            'redirect_uri'  => $redirectUri,
        ]);
        if (isset($answer['scope']) && !str_contains(strtolower($answer['scope']), strtolower($provider->mailScope))) {
            // Google lets people untick it
            throw new MailException(MailException::SCOPE, $provider->getHost());
        }

        return $this->createToken($provider, $answer);
    }

    public function refresh(Provider $provider, App $app, Token $token): Token
    {
        $answer = $this->request($provider, $app, ['grant_type' => 'refresh_token', 'refresh_token' => $token->refresh]);

        return $this->createToken($provider, $answer, $token);
    }

    /**
     * @param array<string, string> $answer
     * @param Token|null            $before Google sends no new refresh token, Microsoft does
     */
    private function createToken(Provider $provider, #[\SensitiveParameter] array $answer, ?Token $before = null): Token
    {
        $refresh = $answer['refresh_token'] ?? $before?->refresh;
        if (!isset($answer['access_token']) || null === $refresh) {
            throw new MailException(MailException::OAUTH, $provider->getHost());
        }

        return new Token($answer['access_token'], time() + (int) ($answer['expires_in'] ?? 3600), $refresh, $before->account ?? self::readAccount($answer['id_token'] ?? ''));
    }

    /**
     * It came straight from the provider over HTTPS, so its signature needs no check. It is only used to tell people whom they
     * signed in as; whether that account may open the mailbox is decided by the mail server.
     */
    private static function readAccount(string $idToken): ?string
    {
        $claims  = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1] ?? '', '-_', '+/')), true);
        $account = is_array($claims) ? $claims['email'] ?? $claims['preferred_username'] ?? null : null;

        return is_string($account) ? mb_strtolower($account) : null;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, string>
     */
    private function request(Provider $provider, App $app, #[\SensitiveParameter] array $parameters): array
    {
        try {
            $response = $this->http->request('POST', $provider->tokenUrl, [
                'headers'       => ['Accept' => 'application/json'],
                'body'          => $parameters + ['client_id' => $app->id, 'client_secret' => $app->secret],
                'timeout'       => 15,
                'max_duration'  => 30,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $answer = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $e) {
            throw new MailException(MailException::OAUTH, $provider->getHost(), $e->getMessage());
        }

        $answer = array_map(strval(...), array_filter(is_array($answer) ? $answer : [], is_scalar(...)));
        if (200 === $status) {
            return $answer;
        }

        $error  = $answer['error'] ?? '';
        $detail = mb_substr(trim((string) preg_replace('/\s+/', ' ', $answer['error_description'] ?? $error ?: "HTTP {$status}")), 0, 300);

        $message = MailException::OAUTH;
        if (in_array($error, self::ENDED, true)) {
            $message = MailException::SIGN_IN;
        } elseif (in_array($error, self::WRONG_APP, true)) {
            $message = MailException::APP;
        }

        throw new MailException($message, $provider->getHost(), $detail);
    }
}
