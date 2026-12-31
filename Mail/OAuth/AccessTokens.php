<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail\OAuth;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailboxRepository;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;

/**
 * The tokens of mailboxes, encrypted with the key of this Mautic. Gets a new access token when the old one has run out.
 */
class AccessTokens
{
    public function __construct(
        private readonly EncryptionHelper $encryption,
        private readonly Apps $apps,
        private readonly Providers $providers,
        private readonly TokenClient $client,
        private readonly MailboxRepository $mailboxes,
    ) {
    }

    /**
     * @param bool $isNew also when the saved one should still work
     *
     * @throws MailException when somebody has to sign in, or the provider can't be reached
     */
    public function get(Mailbox $mailbox, bool $isNew = false): string
    {
        $token = $this->read($mailbox);
        if (null === $token) {
            throw new MailException(MailException::SIGN_IN);
        }
        if ($isNew || !$token->isFresh()) {
            $token = $this->client->refresh($this->providers->get($mailbox), $this->apps->get($mailbox->getAuth()), $token);
            $this->mailboxes->replaceToken($mailbox, $this->encryption->encrypt($token->toJson()));
        }

        return $token->access;
    }

    public function getAccount(Mailbox $mailbox): ?string
    {
        return $this->read($mailbox)?->account;
    }

    /**
     * Doesn't save the mailbox.
     */
    public function set(Mailbox $mailbox, Token $token): void
    {
        $mailbox->setToken($this->encryption->encrypt($token->toJson()));
    }

    private function read(Mailbox $mailbox): ?Token
    {
        $json = $this->encryption->decrypt($mailbox->getToken() ?: '|');

        return is_string($json) ? Token::fromJson($json) : null;
    }
}
