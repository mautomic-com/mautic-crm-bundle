<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;

/**
 * Keeps the apps in the CRM settings, their secrets encrypted with the key of this Mautic.
 */
class Apps
{
    public const PROVIDERS = [Mailbox::GOOGLE, Mailbox::MICROSOFT];

    /** Microsoft's name for "accounts of every organization, and personal ones" */
    public const ANY_TENANT = 'common';

    public function __construct(
        private readonly CrmSettings $settings,
        private readonly EncryptionHelper $encryption,
    ) {
    }

    public function has(string $provider): bool
    {
        return null !== $this->getId($provider);
    }

    public function getId(string $provider): ?string
    {
        return $this->settings->getMailApps()[$provider]['id'] ?? null;
    }

    public function getTenant(string $provider): string
    {
        return $this->settings->getMailApps()[$provider]['tenant'] ?? self::ANY_TENANT;
    }

    /**
     * @throws MailException when there is none, or its secret can't be read any more
     */
    public function get(string $provider): App
    {
        $app    = $this->settings->getMailApps()[$provider] ?? null;
        $secret = null === $app ? false : $this->encryption->decrypt($app['secret'] ?: '|');
        if (null === $app || !is_string($secret)) {
            throw new MailException(MailException::APP);
        }

        return new App($app['id'], $secret, $app['tenant']);
    }

    /**
     * @param string|null $id     null forgets the app
     * @param string|null $secret null keeps the saved one
     */
    public function save(string $provider, ?string $id, #[\SensitiveParameter] ?string $secret, ?string $tenant = null): void
    {
        $apps = $this->settings->getMailApps();
        if (null === $id) {
            unset($apps[$provider]);
        } else {
            $apps[$provider] = [
                'id'     => $id,
                'secret' => null === $secret ? $apps[$provider]['secret'] ?? '' : $this->encryption->encrypt($secret),
                'tenant' => $tenant ?? self::ANY_TENANT,
            ];
        }
        $this->settings->save([CrmSettings::MAIL_APPS => $apps]);
    }
}
