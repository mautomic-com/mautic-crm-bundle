<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Import\ImportOptions;

/**
 * One file with deals, tasks or notes, how to read it, and how far it got.
 */
class Import
{
    /** Uploaded; nothing is saved yet. */
    public const STATUS_NEW = 'new';

    /** Somebody clicked Import. */
    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    private ?int $id = null;

    private string $status = self::STATUS_NEW;

    /** @var array<string, mixed> */
    private array $options = [];

    /** Last row of the file that was read; the headers are row 1. */
    private int $position = 1;

    /** Where that row ends in the file. */
    private int $offset = 0;

    private int $created = 0;

    private int $updated = 0;

    private int $skipped = 0;

    /** While somebody works on it, nobody else does. */
    private ?\DateTimeInterface $lockedUntil = null;

    private ?\DateTimeInterface $finishedAt = null;

    private \DateTimeInterface $addedAt;

    private int $addedBy;

    private ?string $addedByUser;

    /**
     * @param string $type   deals, tasks or notes
     * @param string $stored name in the folder of imports
     * @param int    $total  number of rows without the headers
     */
    public function __construct(
        private string $type,
        private string $name,
        private string $stored,
        private int $total,
        ImportOptions $options,
        User $user,
    ) {
        $this->options     = $options->toArray();
        $this->addedAt     = new \DateTime();
        $this->addedBy     = (int) $user->getId();
        $this->addedByUser = $user->getName();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_imports')
            ->setCustomRepositoryClass(ImportRepository::class)
            ->addIndex(['status'], 'mautomic_import_status');

        $builder->addId();
        $builder->addNamedField('type', 'string', 'type');
        $builder->addNamedField('name', 'string', 'name');
        $builder->addNamedField('stored', 'string', 'stored_name');
        $builder->addNamedField('status', 'string', 'status');
        $builder->addNamedField('options', 'json', 'options');
        $builder->addNamedField('total', 'integer', 'total_rows');
        $builder->addNamedField('position', 'integer', 'last_row');
        $builder->addNamedField('offset', 'integer', 'file_offset');
        $builder->addNamedField('created', 'integer', 'created_records');
        $builder->addNamedField('updated', 'integer', 'updated_records');
        $builder->addNamedField('skipped', 'integer', 'skipped_rows');
        $builder->addNamedField('lockedUntil', 'datetime', 'locked_until', true);
        $builder->addNamedField('finishedAt', 'datetime', 'finished_at', true);
        $builder->addNamedField('addedAt', 'datetime', 'added_at');
        $builder->addNamedField('addedBy', 'integer', 'added_by');
        $builder->addNamedField('addedByUser', 'string', 'added_by_user', true);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStored(): string
    {
        return $this->stored;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getOptions(): ImportOptions
    {
        return ImportOptions::fromArray($this->options);
    }

    public function setOptions(ImportOptions $options): void
    {
        $this->options = $options->toArray();
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function getUpdated(): int
    {
        return $this->updated;
    }

    public function getSkipped(): int
    {
        return $this->skipped;
    }

    public function getProcessed(): int
    {
        return $this->created + $this->updated + $this->skipped;
    }

    public function getLockedUntil(): ?\DateTimeInterface
    {
        return $this->lockedUntil;
    }

    public function getFinishedAt(): ?\DateTimeInterface
    {
        return $this->finishedAt;
    }

    public function getAddedAt(): \DateTimeInterface
    {
        return $this->addedAt;
    }

    /**
     * Whoever starts the import does it with their permissions, and the records are theirs.
     */
    public function setAddedBy(User $user): void
    {
        $this->addedBy     = (int) $user->getId();
        $this->addedByUser = $user->getName();
    }

    public function getAddedBy(): int
    {
        return $this->addedBy;
    }

    public function getAddedByUser(): ?string
    {
        return $this->addedByUser;
    }
}
