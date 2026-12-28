<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Doctrine\DBAL\Exception as DatabaseException;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailboxRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessageRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\MailThreadRepository;
use Psr\Log\LoggerInterface;

/**
 * Brings new messages from the inbox and the folder with sent messages into the CRM. It changes nothing in the mailbox.
 */
class MailboxSync
{
    /** Of larger messages only the beginning is read. Gmail sends up to 25 MB, which takes a third more on the way. */
    private const MAX_SIZE = 41943040;
    private const START    = 1048576;

    private const LOCK_SECONDS = 300;

    /** Names of the folder with sent messages, for servers that don't mark it */
    private const SENT = ['sent', 'sent items', 'sent messages', 'sent mail', 'wysłane', 'elementy wysłane', 'gesendet', 'gesendete elemente'];

    public function __construct(
        private readonly MailConnection $connection,
        private readonly MailParser $parser,
        private readonly ThreadLinker $linker,
        private readonly MailboxRepository $mailboxes,
        private readonly MailThreadRepository $threads,
        private readonly MailMessageRepository $messages,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Goes on for about this long. What is left comes with the next check.
     *
     * @return int|null how many messages are new, or null when somebody else is reading this mailbox
     */
    public function sync(Mailbox $mailbox, int $seconds): ?int
    {
        if (!$this->mailboxes->lock($mailbox, self::LOCK_SECONDS)) {
            return null;
        }

        // Another check could have finished between reading the mailbox from the database and the lock
        $this->mailboxes->refresh($mailbox);
        $until = time() + $seconds;
        $new   = 0;
        $error = null;

        try {
            $client = $this->connection->openImap($mailbox);
            try {
                foreach (array_filter(['INBOX', self::findSentFolder($client)]) as $folder) {
                    $new += $this->readFolder($client, $mailbox, $folder, $until);
                }
            } finally {
                $client->close();
            }
        } catch (MailException $e) {
            $error = $e;
            $this->logger->warning('CRM inbox: mailbox {email} could not be read: {error} {detail}', ['email' => $mailbox->getEmail(), 'error' => $e->getMessage(), 'detail' => $e->detail]);
        } finally {
            // Also after an error of the database, which has let go of the lock already
            if ($this->mailboxes->canSaveMore()) {
                $mailbox->setChecked(new \DateTime(), $error?->getMessage(), $error?->detail);
                $this->mailboxes->saveEntity($mailbox);
                $this->mailboxes->unlock($mailbox);
            }
        }

        return $new;
    }

    public static function findSentFolder(ImapClient $client): ?string
    {
        $folders = $client->getFolders();
        foreach ($folders as $folder) {
            if (in_array('\\sent', $folder['flags'], true)) {
                return $folder['name'];
            }
        }

        foreach ($folders as $folder) {
            $name = (string) preg_replace('~^INBOX[./]~i', '', mb_convert_encoding($folder['name'], 'UTF-8', 'UTF7-IMAP'));
            if (in_array(mb_strtolower($name), self::SENT, true)) {
                return $folder['name'];
            }
        }

        return null;
    }

    private function readFolder(ImapClient $client, Mailbox $mailbox, string $folder, int $until): int
    {
        $validity = $client->open($folder);
        $position = $mailbox->getPosition($folder);
        $uids     = null === $position || $position['validity'] !== $validity ? $client->findSince($mailbox->getSince()) : $client->findAfter($position['uid']);

        $new = 0;
        foreach ($uids as $uid) {
            if (time() >= $until) {
                break;
            }

            $raw = $client->fetch($uid, $client->getSize($uid) > self::MAX_SIZE ? self::START : null);
            try {
                $mailbox->setPosition($folder, $validity, $uid);
                if (null !== $raw && $this->add($mailbox, $this->parser->parse($raw), $folder, $uid)) {
                    ++$new;
                }
                $this->mailboxes->saveEntity($mailbox);
            } catch (DatabaseException $e) {
                // Go around this message the next time, or no other one would ever come in
                $this->logger->error('CRM inbox: message {uid} in {folder} of {email} could not be saved.', ['uid' => $uid, 'folder' => $folder, 'email' => $mailbox->getEmail(), 'exception' => $e]);
                $this->mailboxes->skip($mailbox, $folder, $validity, $uid);

                throw $e;
            }
        }

        return $new;
    }

    /**
     * @return bool false when the message is here already
     */
    private function add(Mailbox $mailbox, ParsedMail $mail, string $folder, int $uid): bool
    {
        $id    = $mail->id ?? sprintf('%s@crm', hash('sha256', implode("\n", [$mail->date?->format('c'), $mail->from['email'] ?? '', $mail->subject, $mail->text])));
        $known = $this->messages->findByMessageId($mailbox, $id);
        if (null !== $known) {
            // Sent from the CRM, or the server gave the messages new numbers
            if (null === $known->getFolder() || $folder === $known->getFolder()) {
                $known->setPlace($folder, $uid);
                $this->messages->saveEntity($known);
            }

            return false;
        }

        $from   = $mail->from ?? $mail->replyTo ?? ['name' => '', 'email' => 'unknown'];
        $others = array_values(array_filter([...$mail->to, ...$mail->cc], static fn (array $address): bool => $address['email'] !== $mailbox->getEmail()));
        $isOurs = 'INBOX' !== $folder || $from['email'] === $mailbox->getEmail() && [] !== $others;
        $person = $isOurs ? $others[0] ?? $from : ($mail->replyTo ?? $from);
        if (!$isOurs && '' === $person['name']) {
            $person['name'] = $from['name'];
        }

        $rootId  = $mail->references[count($mail->references) - 1] ?? $id;
        $thread  = $this->messages->findThread($mailbox, $mail->references, $rootId) ?? new MailThread($mailbox, self::cleanSubject($mail->subject), $person['email']);
        $message = new MailMessage(
            $thread,
            $id,
            $isOurs,
            $from,
            $mail->to,
            $mail->cc,
            $person,
            $mail->subject,
            $mail->text,
            array_map(static fn (array $file): array => ['name' => $file['name'], 'type' => $file['type'], 'size' => $file['size']], $mail->attachments),
            // A date in the future would stay on top of the list
            \DateTime::createFromInterface(min($mail->date ?? new \DateTimeImmutable(), new \DateTimeImmutable())),
            $rootId,
        );
        $message->setPlace($folder, $uid);

        $thread->addMessage($message);
        $this->linker->link($thread, $from['email'] === $mailbox->getEmail() ? '' : $from['email']);
        $this->threads->saveEntity($thread);
        $this->messages->saveEntity($message);

        $other = $this->messages->findThreadOfAnswers($message);
        if (null !== $other) {
            foreach ($this->messages->findByThread($other) as $answer) {
                $this->messages->saveEntity($answer->setThread($thread));
            }
            $this->threads->saveEntity($thread->merge($other));
            $this->threads->deleteEntity($other);
        }
        $this->messages->detachEntity($message);

        return true;
    }

    private static function cleanSubject(string $subject): string
    {
        return trim((string) preg_replace('/^(\s*(re|odp|aw|sv|fwd?|pd|wg)(\[\d+\])?\s*:)+/iu', '', $subject));
    }
}
