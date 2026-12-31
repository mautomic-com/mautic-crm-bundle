<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\AccessTokens;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Providers;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Signs in to the servers of a mailbox.
 */
class MailConnection
{
    private const GOOGLE    = '/(^|\.)(gmail|googlemail|google)\.com$/i';
    private const MICROSOFT = '/(^|\.)(outlook|office365|office|hotmail|live|microsoft)\.com$/i';

    public function __construct(
        private readonly EncryptionHelper $encryption,
        private readonly Providers $providers,
        private readonly AccessTokens $tokens,
    ) {
    }

    public function setPassword(Mailbox $mailbox, #[\SensitiveParameter] string $password): void
    {
        // Google shows it in four groups, which are only for reading
        if (self::isGoogle($mailbox) && 1 === preg_match('/^([a-z]{4}\s){3}[a-z]{4}$/i', trim($password))) {
            $password = (string) preg_replace('/\s/', '', $password);
        }
        $mailbox->setPassword($this->encryption->encrypt($password));
    }

    public static function isGoogle(Mailbox $mailbox): bool
    {
        return 1 === preg_match(self::GOOGLE, (string) $mailbox->getImapHost());
    }

    /**
     * Whether the server puts a copy of what it sends into the folder with sent messages by itself.
     */
    public static function keepsCopies(Mailbox $mailbox): bool
    {
        return !$mailbox->hasPassword() || self::isGoogle($mailbox);
    }

    public function openImap(Mailbox $mailbox): ImapClient
    {
        if (!$mailbox->hasPassword()) {
            return $this->openImapWithToken($mailbox);
        }

        $host = (string) $mailbox->getImapHost();
        if (1 === preg_match(self::MICROSOFT, $host)) {
            throw new MailException(MailException::MICROSOFT, $host);
        }

        $client = new ImapClient($host, $mailbox->getImapPort(), $mailbox->getImapSecurity());
        try {
            $client->login((string) $mailbox->getUsername(), $this->getPassword($mailbox));
        } catch (MailException $e) {
            $client->close();

            throw MailException::LOGIN === $e->getMessage() && self::isGoogle($mailbox) ? new MailException(MailException::GOOGLE, $host, $e->detail) : $e;
        }

        return $client;
    }

    private function openImapWithToken(Mailbox $mailbox): ImapClient
    {
        try {
            return $this->tryToken($mailbox, false);
        } catch (MailException $e) {
            if (MailException::LOGIN !== $e->getMessage()) {
                throw $e;
            }
        }

        // An access token can be withdrawn before its time. A new one works, or its request says what is wrong.
        try {
            return $this->tryToken($mailbox, true);
        } catch (MailException $e) {
            throw MailException::LOGIN === $e->getMessage() ? new MailException(MailException::TOKEN, $e->server, $e->detail) : $e;
        }
    }

    private function tryToken(Mailbox $mailbox, bool $isNew): ImapClient
    {
        $token  = $this->tokens->get($mailbox, $isNew);
        $server = $this->providers->get($mailbox)->imap;
        $client = new ImapClient($server['host'], $server['port'], $server['security']);
        try {
            $client->loginWithToken((string) $mailbox->getUsername(), $token);
        } catch (MailException $e) {
            $client->close();

            throw $e;
        }

        return $client;
    }

    public function getSmtp(Mailbox $mailbox): TransportInterface
    {
        ['host' => $host, 'port' => $port, 'security' => $security] = $this->getSmtpServer($mailbox);

        $smtp = (new EsmtpTransportFactory())->create(new Dsn(
            Mailbox::SSL === $security ? 'smtps' : 'smtp',
            $host,
            $mailbox->getUsername(),
            $mailbox->hasPassword() ? $this->getPassword($mailbox) : $this->tokens->get($mailbox),
            $port,
            [
                // STARTTLS is required, or not used at all: never "when the server offers it"
                'auto_tls'    => Mailbox::NONE === $security ? 'false' : 'true',
                'require_tls' => Mailbox::NONE === $security ? 'false' : 'true',
            ]
        ));
        if (!$mailbox->hasPassword() && $smtp instanceof EsmtpTransport) {
            // Never the token as if it were a password
            $smtp->setAuthenticators([new XOAuth2Authenticator()]);
        }

        return $smtp;
    }

    public function explainSmtpError(Mailbox $mailbox, TransportExceptionInterface $e): MailException
    {
        $isOff = !$mailbox->hasPassword() && str_contains($e->getMessage(), 'SmtpClientAuthentication is disabled');

        return new MailException($isOff ? MailException::SMTP_OFF : MailException::SMTP, $this->getSmtpServer($mailbox)['host'], $e->getMessage(), $e);
    }

    /**
     * @return array{host: string, port: int, security: string}
     */
    private function getSmtpServer(Mailbox $mailbox): array
    {
        return $mailbox->hasPassword()
            ? ['host' => (string) $mailbox->getSmtpHost(), 'port' => $mailbox->getSmtpPort(), 'security' => $mailbox->getSmtpSecurity()]
            : $this->providers->get($mailbox)->smtp;
    }

    /**
     * Signs in to both servers. Changes and sends nothing.
     */
    public function test(Mailbox $mailbox): void
    {
        $this->openImap($mailbox)->close();

        $smtp = $this->getSmtp($mailbox);
        if (!$smtp instanceof EsmtpTransport) {
            return;
        }
        try {
            $smtp->start();
            $smtp->stop();
        } catch (TransportExceptionInterface $e) {
            throw $this->explainSmtpError($mailbox, $e);
        }
    }

    private function getPassword(Mailbox $mailbox): string
    {
        $password = $this->encryption->decrypt((string) $mailbox->getPassword() ?: '|');
        if (!is_string($password)) {
            // The secret key of Mautic is another one than when it was saved
            throw new MailException(MailException::PASSWORD, (string) $mailbox->getImapHost());
        }

        return $password;
    }
}
