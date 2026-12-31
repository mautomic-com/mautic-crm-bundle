<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The way to the page of Google or Microsoft and back.
 */
class SignIn
{
    private const SESSION_KEY = 'mautomic_crm.mailbox.sign_in';
    private const SECONDS     = 900;

    public function __construct(
        private readonly Apps $apps,
        private readonly Providers $providers,
        private readonly TokenClient $client,
        private readonly UrlGeneratorInterface $urls,
        private readonly CoreParametersHelper $parameters,
    ) {
    }

    /**
     * Where the provider sends people back to. It has to be entered there in exactly this form.
     */
    public function getRedirectUri(): string
    {
        $uri  = $this->urls->generate('mautic_mautomic_crm_mailbox_signed_in', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $site = (string) $this->parameters->get('site_url');
        // Behind a proxy Mautic may not notice that its address begins with https
        if (str_starts_with($site, 'https://') && parse_url($site, PHP_URL_HOST) === parse_url($uri, PHP_URL_HOST)) {
            return (string) preg_replace('/^http:/', 'https:', $uri);
        }

        return $uri;
    }

    /**
     * @return string the page of the provider
     */
    public function start(SessionInterface $session, Mailbox $mailbox): string
    {
        $provider = $this->providers->get($mailbox);
        $app      = $this->apps->get($mailbox->getAuth());
        $state    = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $uri      = $this->getRedirectUri();
        // Only this session can finish it, only once and only for this mailbox
        $session->set(self::SESSION_KEY, [
            'state'    => $state,
            'verifier' => $verifier,
            'mailbox'  => $mailbox->getId(),
            'auth'     => $mailbox->getAuth(),
            'username' => $mailbox->getUsername(),
            'uri'      => $uri,
            'until'    => time() + self::SECONDS,
        ]);

        return $provider->authorizeUrl.'?'.http_build_query($provider->parameters + [
            'client_id'             => $app->id,
            'response_type'         => 'code',
            'redirect_uri'          => $uri,
            'scope'                 => implode(' ', $provider->scopes),
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'login_hint'            => (string) $mailbox->getUsername(),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{mailbox: int, auth: string, username: string, verifier: string, uri: string}|null null when nobody has asked for this answer, or too long ago
     */
    public function takeAttempt(SessionInterface $session, string $state): ?array
    {
        $attempt = $session->remove(self::SESSION_KEY);

        return is_array($attempt) && hash_equals($attempt['state'], $state) && $attempt['until'] >= time() ? $attempt : null;
    }

    /**
     * @param array{mailbox: int, auth: string, username: string, verifier: string, uri: string} $attempt
     */
    public function finish(Mailbox $mailbox, array $attempt, #[\SensitiveParameter] string $code): Token
    {
        return $this->client->exchange($this->providers->get($mailbox), $this->apps->get($mailbox->getAuth()), $code, $attempt['verifier'], $attempt['uri']);
    }
}
