<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class Note extends FormEntity
{
    private ?int $id = null;

    private ?string $text = null;

    private string $type = 'general';

    private ?Deal $deal = null;

    private ?Lead $contact = null;

    private ?string $externalId = null;

    public function __clone()
    {
        $this->id         = null;
        $this->externalId = null;

        parent::__clone();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_notes')
            ->setCustomRepositoryClass(NoteRepository::class)
            ->addIndex(['external_id'], 'mautomic_note_external')
            ->addIndex(['note_type'], 'mautomic_note_type');

        $builder->addId();

        $builder->addField('text', 'text');
        $builder->addNamedField('externalId', 'string', 'external_id', true);

        $builder->createField('type', 'string')
            ->columnName('note_type')
            ->build();

        $builder->createManyToOne('deal', Deal::class)
            ->addJoinColumn('deal_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createManyToOne('contact', Lead::class)
            ->addJoinColumn('contact_id', 'id', true, false, 'SET NULL')
            ->build();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('text', new NotBlank([
            'message' => 'mautomic_crm.note.text.required',
        ]));
    }

    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('note')
            ->addListProperties(['id', 'type', 'text'])
            ->addProperties(['deal', 'contact'])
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

    public function getName(): ?string
    {
        return mb_substr($this->text ?? '', 0, 50);
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(?string $text): self
    {
        $this->isChanged('text', $text);
        $this->text = $text;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @param string|null $type null, which the API sends for a missing value, means general
     */
    public function setType(?string $type): self
    {
        $type ??= 'general';
        $this->isChanged('type', $type);
        $this->type = $type;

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
}
