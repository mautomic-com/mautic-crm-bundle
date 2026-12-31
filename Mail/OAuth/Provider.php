<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Where to sign in for a mailbox, and the only servers that get its token.
 */
#[Exclude]
final readonly class Provider
{
    /**
     * @param string[]                                          $scopes     what the CRM asks for
     * @param string                                            $mailScope  without this one it can't read
     * @param array<string, string>                             $parameters more of them for the page to sign in
     * @param array{host: string, port: int, security: string} $imap
     * @param array{host: string, port: int, security: string} $smtp
     */
    public function __construct(
        public string $authorizeUrl,
        public string $tokenUrl,
        public array $scopes,
        public string $mailScope,
        public array $parameters,
        public array $imap,
        public array $smtp,
    ) {
    }

    public function getHost(): string
    {
        return (string) parse_url($this->tokenUrl, PHP_URL_HOST);
    }
}
