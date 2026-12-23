<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * Why a deal was lost. The list is managed in the CRM settings.
 */
class LostReason extends FormEntity
{
    private ?int $id = null;

    private ?string $name = null;

    private int $order = 0;

    public function __clone()
    {
        $this->id = null;

        parent::__clone();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_lost_reasons')
            ->setCustomRepositoryClass(LostReasonRepository::class);

        $builder->addId();

        $builder->addField('name', 'string');

        $builder->createField('order', 'integer')
            ->columnName('reason_order')
            ->build();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new NotBlank([
            'message' => 'mautomic_crm.lost_reason.name.required',
        ]));
        $metadata->addPropertyConstraint('name', new Length(['max' => 191]));
    }

    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('lostReason')
            ->addListProperties(['id', 'name'])
            ->addProperties(['order'])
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

    public function getOrder(): int
    {
        return $this->order;
    }

    public function setOrder(?int $order): self
    {
        $order ??= 0;
        $this->isChanged('order', $order);
        $this->order = $order;

        return $this;
    }
}
