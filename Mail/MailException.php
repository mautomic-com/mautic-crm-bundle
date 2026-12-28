<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Something went wrong with a mail server. The message is a translation key, so that people can read what to do.
 */
#[Exclude]
final class MailException extends \RuntimeException
{
    public const CONNECT   = 'mautomic_crm.mailbox.error.connect';
    public const SECURITY  = 'mautomic_crm.mailbox.error.security';
    public const LOGIN     = 'mautomic_crm.mailbox.error.login';
    public const GOOGLE    = 'mautomic_crm.mailbox.error.google';
    public const MICROSOFT = 'mautomic_crm.mailbox.error.microsoft';
    public const ANSWER    = 'mautomic_crm.mailbox.error.answer';
    public const PASSWORD  = 'mautomic_crm.mailbox.error.password';
    public const SMTP      = 'mautomic_crm.mailbox.error.smtp';

    /**
     * @param self::* $key
     * @param string  $detail what the server said
     */
    public function __construct(string $key, public readonly string $server = '', public readonly string $detail = '', ?\Throwable $previous = null)
    {
        parent::__construct($key, 0, $previous);
    }

    /**
     * @return array<string, string>
     */
    public function getParameters(): array
    {
        return ['%server%' => $this->server, '%detail%' => $this->detail];
    }
}
