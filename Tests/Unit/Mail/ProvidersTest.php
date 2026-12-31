<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Mail;

use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Providers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProvidersTest extends TestCase
{
    #[DataProvider('getMailboxes')]
    public function testTokensGoOnlyToTheProvider(string $auth, string $email, string $tokenUrl, string $imap, string $smtp): void
    {
        $apps = $this->createMock(Apps::class);
        $apps->method('getTenant')->willReturn('example.com');
        $mailbox  = (new Mailbox())->setAuth($auth)->setEmail($email)->setImapHost('evil.test')->setSmtpHost('evil.test');
        $provider = (new Providers($apps))->get($mailbox);

        $this->assertSame($tokenUrl, $provider->tokenUrl);
        $this->assertStringStartsWith('https://', $provider->authorizeUrl);
        $this->assertSame([$imap, $smtp], ["{$provider->imap['host']}:{$provider->imap['port']} {$provider->imap['security']}", "{$provider->smtp['host']}:{$provider->smtp['port']} {$provider->smtp['security']}"]);
        $this->assertStringContainsString($provider->mailScope, implode(' ', $provider->scopes));
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function getMailboxes(): iterable
    {
        $microsoft = 'https://login.microsoftonline.com/example.com/oauth2/v2.0/token';
        yield 'Google' => [Mailbox::GOOGLE, 'sales@example.com', 'https://oauth2.googleapis.com/token', 'imap.gmail.com:993 ssl', 'smtp.gmail.com:465 ssl'];
        yield 'Microsoft 365' => [Mailbox::MICROSOFT, 'sales@example.com', $microsoft, 'outlook.office365.com:993 ssl', 'smtp.office365.com:587 tls'];
        yield 'Outlook.com' => [Mailbox::MICROSOFT, 'sales@hotmail.co.uk', $microsoft, 'outlook.office365.com:993 ssl', 'smtp-mail.outlook.com:587 tls'];
    }
}
