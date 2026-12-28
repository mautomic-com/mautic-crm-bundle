<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;

/**
 * One message of a conversation, as text. Its attachments stay in the mailbox and are read from there.
 */
class MailMessage
{
    private ?int $id = null;

    private Mailbox $mailbox;

    /** The Message-ID can be longer than an index of the database */
    private string $hash;

    /** The first message of the conversation, which can come later than its answers or never */
    private string $rootHash;

    /** Where it is in the mailbox. A message sent from the CRM has no place until the next check. */
    private ?string $folder = null;

    /** As text, like the database gives it: it can be larger than an integer column */
    private ?string $uid = null;

    /** Who sent it from the CRM */
    private ?string $sentByUser = null;

    /**
     * @param array{name: string, email: string}                 $from
     * @param list<array{name: string, email: string}>           $to
     * @param list<array{name: string, email: string}>           $cc
     * @param array{name: string, email: string}                 $person      the other side
     * @param list<array{name: string, type: string, size: int}> $attachments
     */
    public function __construct(
        private MailThread $thread,
        private string $messageId,
        private bool $isOurs,
        private array $from,
        private array $to,
        private array $cc,
        private array $person,
        private string $subject,
        private string $text,
        private array $attachments,
        private \DateTimeInterface $sentAt,
        ?string $rootId = null,
    ) {
        $this->mailbox  = $thread->getMailbox();
        $this->hash     = self::hash($messageId);
        $this->rootHash = self::hash($rootId ?? $messageId);
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_mail_messages')
            ->setCustomRepositoryClass(MailMessageRepository::class)
            ->addUniqueConstraint(['mailbox_id', 'hash'], 'mautomic_mail_message_uniq')
            ->addIndex(['root_hash'], 'mautomic_mail_message_root');

        $builder->addId();

        $builder->createManyToOne('thread', MailThread::class)
            ->addJoinColumn('thread_id', 'id', false, false, 'CASCADE')
            ->build();
        $builder->createManyToOne('mailbox', Mailbox::class)
            ->addJoinColumn('mailbox_id', 'id', false, false, 'CASCADE')
            ->build();
        $builder->addNamedField('messageId', 'text', 'message_id');
        $builder->addNamedField('hash', 'string', 'hash');
        $builder->addNamedField('rootHash', 'string', 'root_hash');
        $builder->addNamedField('isOurs', 'boolean', 'is_ours');
        $builder->addNamedField('from', 'json', 'sender');
        $builder->addNamedField('to', 'json', 'recipients');
        $builder->addNamedField('cc', 'json', 'copies');
        $builder->addNamedField('person', 'json', 'person');
        $builder->addNamedField('subject', 'text', 'subject');
        $builder->addNamedField('text', 'text', 'message_text');
        $builder->addNamedField('attachments', 'json', 'attachments');
        $builder->addNamedField('sentAt', 'datetime', 'sent_at');
        $builder->addNamedField('folder', 'string', 'folder', true);
        $builder->addNamedField('uid', 'bigint', 'uid', true);
        $builder->addNamedField('sentByUser', 'string', 'sent_by_user', true);
    }

    public static function hash(string $messageId): string
    {
        return hash('sha256', $messageId);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getThread(): MailThread
    {
        return $this->thread;
    }

    public function setThread(MailThread $thread): self
    {
        $this->thread = $thread;

        return $this;
    }

    public function getMailbox(): Mailbox
    {
        return $this->mailbox;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getRootHash(): string
    {
        return $this->rootHash;
    }

    /**
     * Whether it was sent from our mailbox.
     */
    public function isOurs(): bool
    {
        return $this->isOurs;
    }

    /**
     * @return array{name: string, email: string}
     */
    public function getFrom(): array
    {
        return $this->from;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getTo(): array
    {
        return $this->to;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getCc(): array
    {
        return $this->cc;
    }

    /**
     * The other side: who wrote to us, or whom we wrote to. Answers go there.
     *
     * @return array{name: string, email: string}
     */
    public function getPerson(): array
    {
        return $this->person;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getText(): string
    {
        return $this->text;
    }

    /**
     * What this message adds, without the earlier ones that mail programs repeat below it.
     */
    public function getNewText(): string
    {
        return rtrim(implode("\n", array_slice(explode("\n", $this->text), 0, $this->findQuote())));
    }

    /**
     * The earlier messages repeated at the end, if any.
     */
    public function getQuotedText(): string
    {
        return trim(implode("\n", array_slice(explode("\n", $this->text), $this->findQuote())));
    }

    /**
     * @return int the line where the repeated messages begin
     */
    private function findQuote(): int
    {
        $lines = explode("\n", $this->text);
        $count = count($lines);

        // Lines with ">" up to the end. Those in the middle are quoted on purpose, with an answer below.
        $start = $count;
        while ($start > 0 && ('' === trim($lines[$start - 1]) || str_starts_with($lines[$start - 1], '>'))) {
            --$start;
        }
        if (!str_contains(implode('', array_slice($lines, $start)), '>')) {
            $start = $count;
        } elseif ($start > 0 && 1 === preg_match('/[\d@].*:\s*$/s', implode("\n", array_slice($lines, max(0, $start - 2), min(2, $start))))) {
            // "On 1 December, Anna <anna@example.com> wrote:", sometimes in two lines
            $start -= 1 === preg_match('/\d/', $lines[$start - 1]) || $start < 2 || '' === trim($lines[$start - 2]) ? 1 : 2;
        }

        // Outlook repeats the headers instead
        for ($i = 0; $i < $start; ++$i) {
            if (1 === preg_match('/^[-_ ]*(Original Message|Wiadomość oryginalna|Oryginalna wiadomość|Ursprüngliche Nachricht)[-_ ]*$/iu', $lines[$i])
                || 1 === preg_match('/^\*?(From|Od|Von|De):/u', $lines[$i]) && 1 === preg_match('/^\*?(Sent|Date|Wysłano|Data|Gesendet|Envoyé):/mu', implode("\n", array_slice($lines, $i + 1, 3)))) {
                $start = $i;
            }
        }

        // A message that is only a quote is shown whole
        return '' === trim(implode('', array_slice($lines, 0, $start))) ? $count : $start;
    }

    /**
     * @return list<array{name: string, type: string, size: int, sizeText: string}>
     */
    public function getAttachments(): array
    {
        return array_map(static fn (array $file): array => $file + ['sizeText' => DealFileStorage::formatSize($file['size'])], $this->attachments);
    }

    public function getSentAt(): \DateTimeInterface
    {
        return $this->sentAt;
    }

    public function getFolder(): ?string
    {
        return $this->folder;
    }

    public function getUid(): ?int
    {
        return null === $this->uid ? null : (int) $this->uid;
    }

    public function setPlace(string $folder, int $uid): self
    {
        $this->folder = $folder;
        $this->uid    = (string) $uid;

        return $this;
    }

    public function getSentByUser(): ?string
    {
        return $this->sentByUser;
    }

    public function setSentByUser(string $name): self
    {
        $this->sentByUser = $name;

        return $this;
    }
}
