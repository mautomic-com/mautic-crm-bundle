<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessageRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\MailThreadRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Answers a conversation from its mailbox, through the server of that mailbox and not the one Mautic sends campaigns with.
 */
class ReplySender
{
    public function __construct(
        private readonly MailConnection $connection,
        private readonly MailThreadRepository $threads,
        private readonly MailMessageRepository $messages,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string[]       $cc
     * @param UploadedFile[] $files
     *
     * @throws MailException when the message was not sent
     */
    public function send(MailThread $thread, User $user, string $text, array $cc = [], array $files = []): MailMessage
    {
        $mailbox  = $thread->getMailbox();
        $earlier  = $this->messages->findByThread($thread);
        $last     = end($earlier) ?: null;
        $person   = $this->getRecipient($thread);
        $from     = ['name' => (string) $mailbox->getName(), 'email' => (string) $mailbox->getEmail()];
        $id       = bin2hex(random_bytes(16)).'@'.(explode('@', $from['email'])[1] ?? 'localhost');
        $quote    = null === $last ? '' : "\n\n".$this->quote($last);
        $ccList   = array_map(static fn (string $address): array => ['name' => '', 'email' => mb_strtolower($address)], array_values($cc));

        $email = (new Email())
            ->from(new Address($from['email'], $from['name']))
            ->to(new Address($person['email'], $person['name']))
            ->cc(...$cc)
            ->subject('Re: '.$thread->getSubject())
            ->text($text.$quote);
        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', $id);
        $references = array_values(array_filter(
            array_map(static fn (MailMessage $message): string => $message->getMessageId(), array_slice($earlier, -20)),
            // An ID that isn't like an address can't be written, and other programs find the conversation by the rest
            static fn (string $reference): bool => 1 === preg_match('/^[\x21-\x7e]+@[\x21-\x7e]+$/', $reference)
        ));
        if ([] !== $references) {
            $headers->addTextHeader('In-Reply-To', '<'.end($references).'>');
            $headers->addTextHeader('References', '<'.implode('> <', $references).'>');
        }

        $attachments = [];
        foreach ($files as $file) {
            $name = $file->getClientOriginalName();
            $type = $file->getMimeType() ?? 'application/octet-stream';
            $email->attachFromPath($file->getPathname(), $name, $type);
            $attachments[] = ['name' => $name, 'type' => $type, 'size' => (int) $file->getSize()];
        }

        try {
            $sent = $this->connection->getSmtp($mailbox)->send($email);
        } catch (TransportExceptionInterface $e) {
            throw new MailException(MailException::SMTP, (string) $mailbox->getSmtpHost(), $e->getMessage(), $e);
        }

        // It is on its way, so from here nothing may look like a failure
        $message = (new MailMessage($thread, $id, true, $from, [$person], $ccList, $person, 'Re: '.$thread->getSubject(), $text.$quote, $attachments, new \DateTime(), $references[0] ?? null))
            ->setSentByUser((string) $user->getName());
        $thread->addMessage($message);
        if (null === $thread->getOwner()) {
            $thread->setOwner($user);
        }
        $this->threads->saveEntity($thread);
        $this->messages->saveEntity($message);

        // Google saves a copy by itself
        if (!MailConnection::isGoogle($mailbox)) {
            $this->saveCopy($thread, $sent?->toString() ?? $email->toString());
        }

        return $message;
    }

    /**
     * Whoever wrote last, or whom we wrote to.
     *
     * @return array{name: string, email: string}
     */
    public function getRecipient(MailThread $thread): array
    {
        $messages = array_reverse($this->messages->findByThread($thread));
        foreach ($messages as $message) {
            if (!$message->isOurs()) {
                return $message->getPerson();
            }
        }

        return isset($messages[0]) ? $messages[0]->getPerson() : ['name' => $thread->getPersonName(), 'email' => $thread->getPersonEmail()];
    }

    /**
     * Others who got the last message from the other side. They get the answer, too, unless somebody removes them.
     *
     * @return string[]
     */
    public function getCc(MailThread $thread): array
    {
        $skipped = [(string) $thread->getMailbox()->getEmail(), $this->getRecipient($thread)['email']];
        foreach (array_reverse($this->messages->findByThread($thread)) as $message) {
            if (!$message->isOurs()) {
                $all = array_map(static fn (array $address): string => $address['email'], [...$message->getTo(), ...$message->getCc()]);

                return array_values(array_unique(array_diff($all, $skipped)));
            }
        }

        return [];
    }

    private function quote(MailMessage $message): string
    {
        $from = $message->getFrom();

        return sprintf(
            "On %s, %s wrote:\n%s",
            $message->getSentAt()->format('Y-m-d H:i'),
            trim($from['name'].' <'.$from['email'].'>'),
            preg_replace('/^/m', '> ', $message->getNewText())
        );
    }

    private function saveCopy(MailThread $thread, string $raw): void
    {
        try {
            $client = $this->connection->openImap($thread->getMailbox());
            try {
                $folder = MailboxSync::findSentFolder($client);
                if (null !== $folder) {
                    $client->append($folder, $raw);
                }
            } finally {
                $client->close();
            }
        } catch (MailException $e) {
            $this->logger->warning('CRM inbox: the answer was sent, but its copy could not be saved in {email}: {error} {detail}', ['email' => $thread->getMailbox()->getEmail(), 'error' => $e->getMessage(), 'detail' => $e->detail]);
        }
    }
}
