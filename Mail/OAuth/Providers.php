<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;

/**
 * Addresses of Google and Microsoft. They are written here and not in the settings, so that nobody can send a token elsewhere.
 */
class Providers
{
    /** Personal mailboxes of Microsoft send through another server than those of companies */
    private const PERSONAL = '/@(outlook|hotmail|live|msn)\.[a-z.]+$/i';

    public function __construct(private readonly Apps $apps)
    {
    }

    public function get(Mailbox $mailbox): Provider
    {
        return match ($mailbox->getAuth()) {
            Mailbox::GOOGLE    => $this->getGoogle(),
            Mailbox::MICROSOFT => $this->getMicrosoft((string) $mailbox->getEmail()),
            default            => throw new \LogicException('This mailbox has a password.'),
        };
    }

    private function getGoogle(): Provider
    {
        return new Provider(
            'https://accounts.google.com/o/oauth2/v2/auth',
            'https://oauth2.googleapis.com/token',
            ['openid', 'email', 'https://mail.google.com/'],
            'https://mail.google.com/',
            // Without them Google sends a refresh token only the first time
            ['access_type' => 'offline', 'prompt' => 'consent'],
            ['host' => 'imap.gmail.com', 'port' => 993, 'security' => Mailbox::SSL],
            ['host' => 'smtp.gmail.com', 'port' => 465, 'security' => Mailbox::SSL],
        );
    }

    private function getMicrosoft(string $email): Provider
    {
        $url = 'https://login.microsoftonline.com/'.rawurlencode($this->apps->getTenant(Mailbox::MICROSOFT)).'/oauth2/v2.0/';

        return new Provider(
            $url.'authorize',
            $url.'token',
            ['openid', 'email', 'offline_access', 'https://outlook.office.com/IMAP.AccessAsUser.All', 'https://outlook.office.com/SMTP.Send'],
            'IMAP.AccessAsUser.All',
            ['prompt' => 'select_account'],
            ['host' => 'outlook.office365.com', 'port' => 993, 'security' => Mailbox::SSL],
            ['host' => 1 === preg_match(self::PERSONAL, $email) ? 'smtp-mail.outlook.com' : 'smtp.office365.com', 'port' => 587, 'security' => Mailbox::TLS],
        );
    }
}
