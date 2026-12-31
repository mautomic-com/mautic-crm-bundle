<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Lets the CRM into one mailbox: with the access token for about an hour, and with the refresh token it gets the next one.
 */
#[Exclude]
final readonly class Token
{
    /**
     * @param int         $expires timestamp
     * @param string|null $account who signed in, when the provider says it
     */
    public function __construct(
        #[\SensitiveParameter] public string $access,
        public int $expires,
        #[\SensitiveParameter] public string $refresh,
        public ?string $account = null,
    ) {
    }

    public function isFresh(): bool
    {
        // Long enough to sign in to a server
        return $this->expires > time() + 60;
    }

    public function toJson(): string
    {
        return json_encode(get_object_vars($this), JSON_THROW_ON_ERROR);
    }

    public static function fromJson(#[\SensitiveParameter] string $json): ?self
    {
        $data = json_decode($json, true);

        return is_array($data) && isset($data['access'], $data['expires'], $data['refresh'])
            ? new self((string) $data['access'], (int) $data['expires'], (string) $data['refresh'], $data['account'] ?? null)
            : null;
    }
}
