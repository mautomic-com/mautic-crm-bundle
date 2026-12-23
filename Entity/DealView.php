<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;

/**
 * Filters of the deal list saved under a name. Belongs to the user who created it; the others see it when it is shared.
 */
class DealView extends FormEntity
{
    private ?int $id = null;

    private ?string $name = null;

    /** @var array<string, mixed> */
    private array $filters = [];

    private bool $isShared = false;

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_deal_views')
            ->setCustomRepositoryClass(DealViewRepository::class);

        $builder->addId();

        $builder->addField('name', 'string');

        $builder->addField('filters', 'json');

        $builder->createField('isShared', 'boolean')
            ->columnName('is_shared')
            ->build();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    /**
     * @return array<string, mixed> as in the page address, see DealFilters
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function setFilters(array $filters): self
    {
        $this->isChanged('filters', $filters);
        $this->filters = $filters;

        return $this;
    }

    public function getIsShared(): bool
    {
        return $this->isShared;
    }

    public function setIsShared(bool $isShared): self
    {
        $this->isChanged('isShared', $isShared);
        $this->isShared = $isShared;

        return $this;
    }
}
