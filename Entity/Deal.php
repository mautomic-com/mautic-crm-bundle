<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class Deal extends FormEntity
{
    /** Mautic asks for the permission "mautomic_crm:export:enable" with it */
    public const ENTITY_NAME = 'mautomic_crm';

    private ?int $id = null;

    private ?string $name = null;

    private ?string $description = null;

    private ?string $amount = null;

    private ?string $currency = null;

    private ?string $source = null;

    private ?string $externalId = null;

    /**
     * When the deal is planned to close.
     */
    private ?\DateTimeInterface $closeDate = null;

    /**
     * When the deal was won or lost, null while it is open.
     */
    private ?\DateTimeInterface $closedAt = null;

    /** When the deal came to its stage */
    private ?\DateTimeInterface $stageSince = null;

    private ?LostReason $lostReason = null;

    private ?string $lostComment = null;

    private ?Pipeline $pipeline = null;

    private ?Stage $stage = null;

    /**
     * The primary contact, also one of the people on the deal.
     */
    private ?Lead $contact = null;

    /**
     * @var Collection<int, DealContact>
     */
    private Collection $people;

    private ?Company $company = null;

    private ?User $owner = null;

    private ?\Mautic\CategoryBundle\Entity\Category $category = null;

    /**
     * @var array<string, string|null>
     */
    private array $customFieldValues = [];

    public function __construct()
    {
        $this->people = new ArrayCollection();
    }

    public function __clone()
    {
        $this->id         = null;
        $this->externalId = null;
        $this->closedAt   = null;
        $this->stageSince = null;

        $people       = $this->people;
        $this->people = new ArrayCollection();
        foreach ($people as $person) {
            $this->people->add(new DealContact($this, $person->getContact(), $person->getRole()));
        }

        parent::__clone();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_deals')
            ->setCustomRepositoryClass(DealRepository::class)
            ->addIndex(['external_id'], 'mautomic_deal_external')
            ->addIndex(['name'], 'mautomic_deal_name')
            ->addIndex(['pipeline_id', 'stage_id'], 'mautomic_deal_pipeline_stage');

        $builder->addIdColumns();

        $builder->addCategory();

        $builder->createField('amount', 'decimal')
            ->precision(15)
            ->scale(2)
            ->nullable()
            ->build();

        $builder->addNullableField('currency', 'string');
        $builder->addNullableField('source', 'string');
        $builder->addNamedField('externalId', 'string', 'external_id', true);

        $builder->createField('closeDate', 'date')
            ->columnName('close_date')
            ->nullable()
            ->build();

        $builder->addNamedField('stageSince', 'datetime', 'stage_since', true);

        $builder->createField('closedAt', 'datetime')
            ->columnName('closed_at')
            ->nullable()
            ->build();

        $builder->createManyToOne('lostReason', LostReason::class)
            ->addJoinColumn('lost_reason_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->addNullableField('lostComment', 'text', 'lost_comment');

        $builder->createManyToOne('pipeline', Pipeline::class)
            ->addJoinColumn('pipeline_id', 'id', false)
            ->build();

        $builder->createManyToOne('stage', Stage::class)
            ->addJoinColumn('stage_id', 'id', false)
            ->build();

        $builder->createManyToOne('contact', Lead::class)
            ->addJoinColumn('contact_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createOneToMany('people', DealContact::class)
            ->mappedBy('deal')
            ->setOrderBy(['id' => 'ASC'])
            ->cascadePersist()
            ->build();

        $builder->createManyToOne('company', Company::class)
            ->addJoinColumn('company_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createManyToOne('owner', User::class)
            ->addJoinColumn('owner_id', 'id', true, false, 'SET NULL')
            ->build();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new NotBlank([
            'message' => 'mautomic_crm.deal.name.required',
        ]));
        $metadata->addConstraint(new Callback('validatePrimaryContact'));
    }

    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('deal')
            ->addListProperties(['id', 'name', 'amount', 'stage'])
            ->addProperties([
                'description',
                'currency',
                'source',
                'externalId',
                'closeDate',
                'closedAt',
                'stageSince',
                'lostReason',
                'lostComment',
                'pipeline',
                'contact',
                'company',
                'owner',
                'category',
                'customFieldValues',
            ])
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
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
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

    public function getAmount(): ?string
    {
        return $this->amount;
    }

    public function setAmount(?string $amount): self
    {
        $this->isChanged('amount', $amount);
        $this->amount = $amount;

        return $this;
    }

    /**
     * Where the deal came from; null means unknown. See Helper\DealSource.
     */
    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $source = trim((string) $source) ?: null;
        $this->isChanged('source', $source);
        $this->source = $source;

        return $this;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(?string $currency): self
    {
        $currency = strtoupper(trim((string) $currency)) ?: null;
        $this->isChanged('currency', $currency);
        $this->currency = $currency;

        return $this;
    }

    public function getCloseDate(): ?\DateTimeInterface
    {
        return $this->closeDate;
    }

    public function setCloseDate(?\DateTimeInterface $closeDate): self
    {
        $this->isChanged('closeDate', $closeDate);
        $this->closeDate = $closeDate;

        return $this;
    }

    public function getClosedAt(): ?\DateTimeInterface
    {
        return $this->closedAt;
    }

    public function getStageSince(): ?\DateTimeInterface
    {
        return $this->stageSince;
    }

    public function setStageSince(\DateTimeInterface $stageSince): self
    {
        $this->stageSince = $stageSince;

        return $this;
    }

    /**
     * Midnights since the deal came to its stage, in the time zone of the user. Closed deals don't count them.
     */
    public function getDaysInStage(\DateTimeImmutable $today = new \DateTimeImmutable('today')): ?int
    {
        if (null === $this->stageSince || Stage::TYPE_OPEN !== $this->stage?->getType()) {
            return null;
        }

        $since = \DateTimeImmutable::createFromInterface($this->stageSince)->setTimezone($today->getTimezone())->setTime(0, 0);

        return max(0, (int) $since->diff($today)->format('%r%a'));
    }

    /**
     * Whether the deal has been in its stage for too long, see DealRepository::addStuckCondition() for the same in a query.
     */
    public function isStuck(): bool
    {
        $limit = $this->stage?->getDayLimit();

        return null !== $limit && $this->getDaysInStage() >= $limit;
    }

    public function setClosedAt(?\DateTimeInterface $closedAt): self
    {
        $this->isChanged('closedAt', $closedAt);
        $this->closedAt = $closedAt;

        return $this;
    }

    public function getLostReason(): ?LostReason
    {
        return $this->lostReason;
    }

    public function setLostReason(?LostReason $lostReason): self
    {
        $this->isChanged('lostReason', $lostReason);
        $this->lostReason = $lostReason;

        return $this;
    }

    public function getLostComment(): ?string
    {
        return $this->lostComment;
    }

    public function setLostComment(?string $lostComment): self
    {
        $this->isChanged('lostComment', $lostComment);
        $this->lostComment = $lostComment;

        return $this;
    }

    /**
     * Makes the closing date and the lost reason match the stage. Called before every save.
     */
    public function updateClosing(\DateTimeInterface $now): self
    {
        $type = $this->stage?->getType();

        if ('lost' !== $type) {
            $this->setLostReason(null);
            $this->setLostComment(null);
        }

        if (!\in_array($type, ['won', 'lost'], true)) {
            $this->setClosedAt(null);
        } elseif (null === $this->closedAt) {
            $this->setClosedAt($now);
        }

        return $this;
    }

    public function getPipeline(): ?Pipeline
    {
        return $this->pipeline;
    }

    public function setPipeline(?Pipeline $pipeline): self
    {
        $this->isChanged('pipeline', $pipeline);
        $this->pipeline = $pipeline;

        return $this;
    }

    public function getStage(): ?Stage
    {
        return $this->stage;
    }

    public function setStage(?Stage $stage): self
    {
        // Won, lost and open are different outcomes: the date of the previous one doesn't apply any more.
        if ($this->stage?->getType() !== $stage?->getType()) {
            $this->setClosedAt(null);
        }

        $this->isChanged('stage', $stage);
        $this->stage = $stage;

        return $this;
    }

    public function getContact(): ?Lead
    {
        return $this->contact;
    }

    /**
     * Sets the primary contact and puts them on the deal. The previous primary contact stays on the deal.
     */
    public function setContact(?Lead $contact): self
    {
        $this->isChanged('contact', $contact);
        $this->contact = $contact;

        if (null !== $contact) {
            $this->addPerson($contact);
        }

        return $this;
    }

    /**
     * Everyone on the deal, the primary contact first.
     *
     * @return DealContact[]
     */
    public function getPeople(): array
    {
        $people = $this->people->toArray();
        usort($people, static fn (DealContact $a, DealContact $b): int => $b->isPrimary() <=> $a->isPrimary());

        return $people;
    }

    public function getPerson(?Lead $contact): ?DealContact
    {
        foreach ($this->people as $person) {
            if ($person->isFor($contact)) {
                return $person;
            }
        }

        return null;
    }

    /**
     * Someone who is already on the deal keeps their role.
     */
    public function addPerson(Lead $contact, ?string $role = null): DealContact
    {
        $person = $this->getPerson($contact);
        if (null === $person) {
            $person = new DealContact($this, $contact, $role);
            $this->people->add($person);
            $this->addPersonChange($person, null, $role);
        }

        return $person;
    }

    public function changeRole(DealContact $person, ?string $role): self
    {
        if ($person->getRole() !== $role) {
            $this->addPersonChange($person, $person->getRole(), $role);
            $person->setRole($role);
        }

        return $this;
    }

    public function removePerson(DealContact $person): self
    {
        if ($this->people->removeElement($person)) {
            $this->addPersonChange($person, $person->getRole(), null);
        }

        return $this;
    }

    /**
     * The person who was the primary contact when this deal was loaded, if the primary contact is now cleared.
     */
    public function getClearedPrimary(): ?DealContact
    {
        $previousId = (int) ($this->changes['contact'][0] ?? 0);
        if (null !== $this->contact || 0 === $previousId) {
            return null;
        }

        foreach ($this->people as $person) {
            if ((int) $person->getContact()->getId() === $previousId) {
                return $person;
            }
        }

        return null;
    }

    /**
     * A deal with several people can't lose its primary contact without getting a new one.
     */
    public function validatePrimaryContact(ExecutionContextInterface $context): void
    {
        if (null !== $this->getClearedPrimary() && $this->people->count() > 1) {
            $context->buildViolation('mautomic_crm.deal.contact.choose_primary')->atPath('contact')->addViolation();
        }
    }

    /**
     * For the audit log: contact ID => [old role, new role].
     */
    private function addPersonChange(DealContact $person, ?string $oldRole, ?string $newRole): void
    {
        $this->changes['people'][(int) $person->getContact()->getId()] = [$oldRole, $newRole];
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    public function setCompany(?Company $company): self
    {
        $this->isChanged('company', $company);
        $this->company = $company;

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

    public function getCategory(): ?\Mautic\CategoryBundle\Entity\Category
    {
        return $this->category;
    }

    public function setCategory(?\Mautic\CategoryBundle\Entity\Category $category): self
    {
        $this->isChanged('category', $category);
        $this->category = $category;

        return $this;
    }

    /**
     * @return array<string, string|null>
     */
    public function getCustomFieldValues(): array
    {
        return $this->customFieldValues;
    }

    /**
     * @param array<string, string|null> $customFieldValues
     */
    public function setCustomFieldValues(array $customFieldValues): self
    {
        $this->customFieldValues = $customFieldValues;

        return $this;
    }
}
