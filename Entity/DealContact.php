<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\LeadBundle\Entity\Lead;

/**
 * A person on a deal. The deal's primary contact is one of them; Deal::$contact says which one.
 */
class DealContact
{
    public const ROLE_DECISION_MAKER = 'decision_maker';
    public const ROLE_CHAMPION       = 'champion';
    public const ROLE_FINANCE        = 'finance';
    public const ROLE_USER           = 'user';
    public const ROLE_OTHER          = 'other';

    public const ROLES = [
        self::ROLE_DECISION_MAKER,
        self::ROLE_CHAMPION,
        self::ROLE_FINANCE,
        self::ROLE_USER,
        self::ROLE_OTHER,
    ];

    private ?int $id = null;

    /**
     * @param string|null $role one of self::ROLES, or null when nobody has chosen one yet
     */
    public function __construct(
        private Deal $deal,
        private Lead $contact,
        private ?string $role = null,
    ) {
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_deal_contacts')
            ->setCustomRepositoryClass(DealContactRepository::class)
            ->addUniqueConstraint(['deal_id', 'contact_id'], 'mautomic_deal_contact_uniq');

        $builder->addId();

        $builder->createManyToOne('deal', Deal::class)
            ->inversedBy('people')
            ->addJoinColumn('deal_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->createManyToOne('contact', Lead::class)
            ->addJoinColumn('contact_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->createField('role', 'string')
            ->length(32)
            ->nullable()
            ->build();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeal(): Deal
    {
        return $this->deal;
    }

    public function getContact(): Lead
    {
        return $this->contact;
    }

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function setRole(?string $role): self
    {
        $this->role = $role;

        return $this;
    }

    public function isPrimary(): bool
    {
        return $this->isFor($this->deal->getContact());
    }

    public function isFor(?Lead $contact): bool
    {
        if ($this->contact === $contact) {
            return true;
        }

        // Contacts that aren't saved yet have no ID, so they only match as the same object.
        $contactId = (int) $contact?->getId();

        return $contactId > 0 && $contactId === (int) $this->contact->getId();
    }
}
