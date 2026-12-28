<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;

/**
 * A conversation in the CRM inbox: messages that answer each other. The team handles it as one thing.
 */
class MailThread
{
    public const OPEN = 'open';
    public const DONE = 'done';

    /** Of the mail from before the mailbox was connected, only this is still to be handled */
    private const HISTORY = '-7 days';

    private ?int $id = null;

    private string $status = self::DONE;

    private bool $isRead = true;

    private string $personName = '';

    private string $snippet = '';

    private bool $isAnswered = false;

    private \DateTimeInterface $lastMessageAt;

    private ?User $owner = null;

    private ?Lead $contact = null;

    private ?Deal $deal = null;

    public function __construct(
        private Mailbox $mailbox,
        private string $subject,
        private string $personEmail,
    ) {
        $this->lastMessageAt = new \DateTime('@0');
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_mail_threads')
            ->setCustomRepositoryClass(MailThreadRepository::class)
            ->addIndex(['status', 'last_message_at'], 'mautomic_mail_thread_status')
            ->addIndex(['person_email'], 'mautomic_mail_thread_person');

        $builder->addId();

        $builder->createManyToOne('mailbox', Mailbox::class)
            ->addJoinColumn('mailbox_id', 'id', false, false, 'CASCADE')
            ->build();
        $builder->addNamedField('subject', 'text', 'subject');
        $builder->addNamedField('personName', 'string', 'person_name');
        $builder->addNamedField('personEmail', 'string', 'person_email');
        $builder->addNamedField('snippet', 'string', 'snippet');
        $builder->addNamedField('status', 'string', 'status');
        $builder->addNamedField('isRead', 'boolean', 'is_read');
        $builder->addNamedField('isAnswered', 'boolean', 'is_answered');
        $builder->addNamedField('lastMessageAt', 'datetime', 'last_message_at');

        foreach (['owner' => User::class, 'contact' => Lead::class, 'deal' => Deal::class] as $field => $entity) {
            $builder->createManyToOne($field, $entity)
                ->addJoinColumn($field.'_id', 'id', true, false, 'SET NULL')
                ->build();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMailbox(): Mailbox
    {
        return $this->mailbox;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getPersonEmail(): string
    {
        return $this->personEmail;
    }

    /**
     * The name of the other side, or the address when they have none.
     */
    public function getPersonName(): string
    {
        return '' === $this->personName ? $this->personEmail : $this->personName;
    }

    public function hasPersonName(): bool
    {
        return '' !== $this->personName;
    }

    /**
     * The beginning of the last message.
     */
    public function getSnippet(): string
    {
        return $this->snippet;
    }

    public function getLastMessageAt(): \DateTimeInterface
    {
        return $this->lastMessageAt;
    }

    /**
     * Whether the last message is ours.
     */
    public function isAnswered(): bool
    {
        return $this->isAnswered;
    }

    /**
     * A message from the other side opens a conversation again, also a finished one. Ours changes no status: somebody
     * can write first, and there is nothing to handle until an answer comes.
     */
    public function addMessage(MailMessage $message): self
    {
        $person = $message->getPerson();
        if ('' === $this->personName && $person['email'] === $this->personEmail) {
            $this->personName = $person['name'];
        }

        // Older ones come later when the folder with sent messages is read after the inbox
        if ($message->getSentAt() < $this->lastMessageAt) {
            return $this;
        }

        $this->lastMessageAt = $message->getSentAt();
        $this->isAnswered    = $message->isOurs();
        $this->snippet       = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $message->getNewText())), 0, 150);

        $connectedAt = $this->mailbox->getDateAdded();
        if (!$message->isOurs()) {
            $isOpen       = null === $connectedAt || $message->getSentAt() > \DateTime::createFromInterface($connectedAt)->modify(self::HISTORY);
            $this->status = $isOpen ? self::OPEN : self::DONE;
            $this->isRead = !$isOpen;
        } elseif (null !== $connectedAt && $message->getSentAt() < $connectedAt) {
            // Answered before anybody saw it here
            $this->status = self::DONE;
            $this->isRead = true;
        }

        return $this;
    }

    /**
     * Joins the other half of this conversation, when the message between them comes last.
     */
    public function merge(self $other): self
    {
        $this->owner ??= $other->owner;
        $this->contact ??= $other->contact;
        $this->deal ??= $other->deal;

        if ($other->lastMessageAt >= $this->lastMessageAt) {
            $this->lastMessageAt = $other->lastMessageAt;
            $this->isAnswered    = $other->isAnswered;
            $this->snippet       = $other->snippet;
            $this->status        = $other->status;
            $this->isRead        = $other->isRead;
        }

        return $this;
    }

    public function isOpen(): bool
    {
        return self::OPEN === $this->status;
    }

    public function setOpen(bool $isOpen): self
    {
        $this->status = $isOpen ? self::OPEN : self::DONE;

        return $this;
    }

    /**
     * Whether anybody in the team has opened it since the last message.
     */
    public function isRead(): bool
    {
        return $this->isRead;
    }

    public function setRead(bool $isRead): self
    {
        $this->isRead = $isRead;

        return $this;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): self
    {
        $this->owner = $owner;

        return $this;
    }

    public function getContact(): ?Lead
    {
        return $this->contact;
    }

    public function setContact(?Lead $contact): self
    {
        $this->contact = $contact;

        return $this;
    }

    public function getDeal(): ?Deal
    {
        return $this->deal;
    }

    public function setDeal(?Deal $deal): self
    {
        $this->deal = $deal;

        return $this;
    }
}
