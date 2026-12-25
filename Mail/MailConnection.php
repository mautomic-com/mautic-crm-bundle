<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Dsn;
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

    public function __construct(private readonly EncryptionHelper $encryption)
    {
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

    public function openImap(Mailbox $mailbox): ImapClient
    {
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

    public function getSmtp(Mailbox $mailbox): TransportInterface
    {
        return (new EsmtpTransportFactory())->create(new Dsn(
            Mailbox::SSL === $mailbox->getSmtpSecurity() ? 'smtps' : 'smtp',
            (string) $mailbox->getSmtpHost(),
            $mailbox->getUsername(),
            $this->getPassword($mailbox),
            $mailbox->getSmtpPort(),
            [
                // STARTTLS is required, or not used at all: never "when the server offers it"
                'auto_tls'    => Mailbox::NONE === $mailbox->getSmtpSecurity() ? 'false' : 'true',
                'require_tls' => Mailbox::NONE === $mailbox->getSmtpSecurity() ? 'false' : 'true',
            ]
        ));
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
            throw new MailException(MailException::SMTP, (string) $mailbox->getSmtpHost(), $e->getMessage(), $e);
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
