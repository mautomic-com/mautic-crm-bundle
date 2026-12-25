<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class Task extends FormEntity
{
    /** Mautic asks for the permission "mautomic_crm:export:enable" with it */
    public const ENTITY_NAME = 'mautomic_crm';

    public const REMINDER_CUSTOM = 'custom';

    /** Reminders that follow the due date, with the time to the due date. */
    public const REMINDER_OFFSETS = [
        'due'         => '-0 minutes',
        'hour_before' => '-1 hour',
        'day_before'  => '-1 day',
    ];

    private ?int $id = null;

    private ?string $title = null;

    private ?string $description = null;

    private ?\DateTimeInterface $dueDate = null;

    private string $status = 'open';

    private string $priority = 'normal';

    private ?Deal $deal = null;

    private ?Lead $contact = null;

    private ?User $owner = null;

    /** A key of REMINDER_OFFSETS, REMINDER_CUSTOM, or null for no reminder. */
    private ?string $reminderType = null;

    private ?\DateTimeInterface $reminderDate = null;

    private bool $reminderSent = false;

    /** Until then the task is in no queue. */
    private ?\DateTimeInterface $snoozedUntil = null;

    private ?\DateTimeInterface $completedAt = null;

    private ?int $completedBy = null;

    private ?string $completedByUser = null;

    private ?string $externalId = null;

    public function __clone()
    {
        $this->id              = null;
        $this->externalId      = null;
        $this->completedAt     = null;
        $this->completedBy     = null;
        $this->completedByUser = null;
        $this->reminderSent    = false;
        $this->snoozedUntil    = null;

        parent::__clone();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_tasks')
            ->setCustomRepositoryClass(TaskRepository::class)
            ->addIndex(['external_id'], 'mautomic_task_external')
            ->addIndex(['status'], 'mautomic_task_status')
            ->addIndex(['due_date'], 'mautomic_task_due_date')
            ->addIndex(['owner_id'], 'mautomic_task_owner');

        $builder->addId();

        $builder->addField('title', 'string');

        $builder->addNullableField('description', 'text');

        $builder->createField('dueDate', 'datetime')
            ->columnName('due_date')
            ->nullable()
            ->build();

        $builder->addField('status', 'string');

        $builder->addField('priority', 'string');

        $builder->createField('reminderType', 'string')
            ->columnName('reminder_type')
            ->length(20)
            ->nullable()
            ->build();

        $builder->createField('reminderDate', 'datetime')
            ->columnName('reminder_date')
            ->nullable()
            ->build();

        $builder->createField('reminderSent', 'boolean')
            ->columnName('reminder_sent')
            ->build();

        $builder->addNamedField('snoozedUntil', 'datetime', 'snoozed_until', true);
        $builder->addNamedField('completedAt', 'datetime', 'completed_at', true);
        $builder->addNamedField('completedBy', 'integer', 'completed_by', true);
        $builder->addNamedField('completedByUser', 'string', 'completed_by_user', true);
        $builder->addNamedField('externalId', 'string', 'external_id', true);

        $builder->createManyToOne('deal', Deal::class)
            ->addJoinColumn('deal_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createManyToOne('contact', Lead::class)
            ->addJoinColumn('contact_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createManyToOne('owner', User::class)
            ->addJoinColumn('owner_id', 'id', true, false, 'SET NULL')
            ->build();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('title', new NotBlank([
            'message' => 'mautomic_crm.task.title.required',
        ]));
    }

    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('task')
            ->addListProperties(['id', 'title', 'dueDate', 'status', 'priority'])
            ->addProperties(['description', 'deal', 'contact', 'owner', 'reminderType', 'reminderDate', 'reminderSent', 'snoozedUntil', 'completedAt', 'completedByUser'])
            ->build();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * ID of this record in the system it was imported from.
     */
    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): self
    {
        $this->isChanged('externalId', $externalId);
        $this->externalId = $externalId;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->isChanged('title', $title);
        $this->title = $title;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->isChanged('description', $description);
        $this->description = $description;

        return $this;
    }

    public function getDueDate(): ?\DateTimeInterface
    {
        return $this->dueDate;
    }

    public function setDueDate(?\DateTimeInterface $dueDate): self
    {
        if ($this->dueDate == $dueDate) {
            return $this;
        }

        $this->isChanged('dueDate', $dueDate);
        $this->dueDate      = $dueDate;
        $this->snoozedUntil = null;
        $this->moveReminder();

        return $this;
    }

    /**
     * Moves the due date and hides the task from the queues until then.
     */
    public function snooze(\DateTime $until): self
    {
        $this->setDueDate($until);
        $this->isChanged('snoozedUntil', $until);
        $this->snoozedUntil = $until;

        return $this;
    }

    public function getSnoozedUntil(): ?\DateTimeInterface
    {
        return $this->snoozedUntil;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * @param string|null $status null, which the API sends for a missing value, means open
     */
    public function setStatus(?string $status): self
    {
        $status ??= 'open';
        $this->isChanged('status', $status);
        $this->status = $status;

        return $this;
    }

    public function isCompleted(): bool
    {
        return 'completed' === $this->status;
    }

    public function isOverdue(): bool
    {
        return !$this->isCompleted() && null !== $this->dueDate && $this->dueDate < new \DateTime();
    }

    public function getCompletedAt(): ?\DateTimeInterface
    {
        return $this->completedAt;
    }

    public function getCompletedBy(): ?int
    {
        return $this->completedBy;
    }

    public function getCompletedByUser(): ?string
    {
        return $this->completedByUser;
    }

    /**
     * Makes the completion date match the status. Called before every save.
     *
     * @param User|null $user who saves the task; without an ID when nobody is logged in
     */
    public function updateCompletion(\DateTimeInterface $now, ?User $user): self
    {
        if ($this->isCompleted() === (null !== $this->completedAt)) {
            return $this;
        }

        $completedAt = $this->isCompleted() ? $now : null;
        $this->isChanged('completedAt', $completedAt);
        $this->completedAt     = $completedAt;
        $this->completedBy     = null === $completedAt ? null : $user?->getId();
        $this->completedByUser = null === $this->completedBy ? null : $user->getName();

        return $this;
    }

    /**
     * For a task that was completed in another system.
     */
    public function completeAt(\DateTimeInterface $date, ?User $user): self
    {
        $this->setStatus('completed');
        $this->completedAt = null;

        return $this->updateCompletion($date, $user);
    }

    public function getPriority(): string
    {
        return $this->priority;
    }

    /**
     * @param string|null $priority null, which the API sends for a missing value, means normal
     */
    public function setPriority(?string $priority): self
    {
        $priority ??= 'normal';
        $this->isChanged('priority', $priority);
        $this->priority = $priority;

        return $this;
    }

    public function getDeal(): ?Deal
    {
        return $this->deal;
    }

    public function setDeal(?Deal $deal): self
    {
        $this->isChanged('deal', $deal);
        $this->deal = $deal;

        return $this;
    }

    public function getContact(): ?Lead
    {
        return $this->contact;
    }

    public function setContact(?Lead $contact): self
    {
        $this->isChanged('contact', $contact);
        $this->contact = $contact;

        return $this;
    }

    /**
     * Whose record it is: like a contact in Mautic, it belongs to its owner, or to whoever created it when it has none.
     */
    public function getPermissionUser(): ?int
    {
        return $this->owner?->getId() ?? $this->getCreatedBy();
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): self
    {
        $this->isChanged('owner', $owner);
        $this->owner = $owner;

        return $this;
    }

    public function getReminderDate(): ?\DateTimeInterface
    {
        return $this->reminderDate;
    }

    /**
     * Sets a date chosen by hand, which stays when the due date moves.
     */
    public function setReminderDate(?\DateTimeInterface $reminderDate): self
    {
        $type = null === $reminderDate ? null : self::REMINDER_CUSTOM;
        $this->isChanged('reminderType', $type);
        $this->reminderType = $type;
        $this->changeReminderDate($reminderDate);

        return $this;
    }

    public function getReminderType(): ?string
    {
        return $this->reminderType;
    }

    /**
     * @param string|null $reminderType a key of REMINDER_OFFSETS, REMINDER_CUSTOM (then set the date too), or null for no reminder
     */
    public function setReminderType(?string $reminderType): self
    {
        if ($this->reminderType === $reminderType) {
            return $this;
        }

        $this->isChanged('reminderType', $reminderType);
        $this->reminderType = $reminderType;

        if (null === $reminderType) {
            $this->changeReminderDate(null);
        } else {
            $this->moveReminder();
        }

        return $this;
    }

    /**
     * Whether the reminder follows the due date.
     */
    public function hasRelativeReminder(): bool
    {
        return isset(self::REMINDER_OFFSETS[(string) $this->reminderType]);
    }

    private function moveReminder(): void
    {
        if (!$this->hasRelativeReminder()) {
            return;
        }

        if (null === $this->dueDate) {
            $this->changeReminderDate(null);

            return;
        }

        $now      = new \DateTime();
        $reminder = \DateTime::createFromInterface($this->dueDate)->modify(self::REMINDER_OFFSETS[$this->reminderType]);

        // "1 day before" for a task due in an hour: too late for that, so remind when it is due
        if ($reminder < $now && $this->dueDate > $now) {
            $reminder = \DateTime::createFromInterface($this->dueDate);
        }

        $this->changeReminderDate($reminder);
    }

    private function changeReminderDate(?\DateTimeInterface $reminderDate): void
    {
        if ($this->reminderDate == $reminderDate) {
            return;
        }

        $this->isChanged('reminderDate', $reminderDate);
        $this->reminderDate = $reminderDate;
        $this->setReminderSent(false);
    }

    public function isReminderSent(): bool
    {
        return $this->reminderSent;
    }

    public function getReminderSent(): bool
    {
        return $this->reminderSent;
    }

    public function setReminderSent(bool $reminderSent): self
    {
        $this->isChanged('reminderSent', $reminderSent);
        $this->reminderSent = $reminderSent;

        return $this;
    }
}
