<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The app that a company has registered at Google or Microsoft for its CRM.
 */
#[Exclude]
final readonly class App
{
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public string $tenant = Apps::ANY_TENANT,
    ) {
    }
}
