<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;

/**
 * A file attached to a deal. Helper\DealFileStorage keeps the file itself.
 */
class DealFile
{
    private ?int $id = null;

    private ?int $addedBy;

    private ?string $addedByUser;

    /**
     * @param string $name   as the user sees it
     * @param string $stored name in the folder of the deal; it says nothing about the file and has no extension
     * @param int    $size   in bytes
     */
    public function __construct(
        private Deal $deal,
        private string $name,
        private string $stored,
        private int $size,
        private \DateTimeInterface $addedAt,
        ?User $user,
    ) {
        $this->addedBy     = null === $user ? null : (int) $user->getId();
        $this->addedByUser = $user?->getName();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_deal_files')
            ->setCustomRepositoryClass(DealFileRepository::class);

        $builder->addId();

        $builder->createManyToOne('deal', Deal::class)
            ->addJoinColumn('deal_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->addNamedField('name', 'string', 'name');
        $builder->addNamedField('stored', 'string', 'stored_name');
        $builder->addNamedField('size', 'integer', 'size');
        $builder->addNamedField('addedAt', 'datetime', 'added_at');
        $builder->addNamedField('addedBy', 'integer', 'added_by', true);
        $builder->addNamedField('addedByUser', 'string', 'added_by_user', true);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeal(): Deal
    {
        return $this->deal;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStored(): string
    {
        return $this->stored;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getSizeText(): string
    {
        return DealFileStorage::formatSize($this->size);
    }

    public function getAddedAt(): \DateTimeInterface
    {
        return $this->addedAt;
    }

    public function getAddedBy(): ?int
    {
        return $this->addedBy;
    }

    public function getAddedByUser(): ?string
    {
        return $this->addedByUser;
    }
}
