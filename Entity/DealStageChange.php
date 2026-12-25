<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\UserBundle\Entity\User;

/**
 * One move of a deal to another stage. Keeps the names, so the history stays readable when a stage is renamed or deleted.
 */
class DealStageChange
{
    private ?int $id = null;

    private Deal $deal;

    private ?Stage $fromStage;

    private ?Stage $toStage;

    private string $fromName;

    private string $toName;

    private \DateTimeInterface $changedAt;

    /** When the deal had come to the stage it left */
    private ?\DateTimeInterface $fromSince;

    private ?int $changedBy;

    private ?string $changedByUser;

    /**
     * @param User|null   $user     null when nobody is logged in
     * @param string|null $campaign name of the campaign that moved the deal. Then the user isn't recorded, even if the
     *                              campaign ran because of something they did.
     */
    public function __construct(Deal $deal, Stage $from, Stage $to, \DateTimeInterface $now, ?User $user, ?string $campaign = null)
    {
        $this->deal          = $deal;
        $this->fromStage     = $from;
        $this->toStage       = $to;
        $this->fromName      = (string) $from->getName();
        $this->toName        = (string) $to->getName();
        $this->changedAt     = $now;
        $this->fromSince     = $deal->getStageSince();
        $this->changedBy     = null === $campaign ? $user?->getId() : null;
        $this->changedByUser = $campaign ?? (null === $this->changedBy ? null : $user?->getName());
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_deal_stage_changes')
            ->setCustomRepositoryClass(DealStageChangeRepository::class);

        $builder->addId();

        $builder->createManyToOne('deal', Deal::class)
            ->addJoinColumn('deal_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->createManyToOne('fromStage', Stage::class)
            ->addJoinColumn('from_stage_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createManyToOne('toStage', Stage::class)
            ->addJoinColumn('to_stage_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->addNamedField('fromName', 'string', 'from_name');
        $builder->addNamedField('toName', 'string', 'to_name');
        $builder->addNamedField('changedAt', 'datetime', 'changed_at');
        $builder->addNamedField('fromSince', 'datetime', 'from_since', true);
        $builder->addNamedField('changedBy', 'integer', 'changed_by', true);
        $builder->addNamedField('changedByUser', 'string', 'changed_by_user', true);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeal(): Deal
    {
        return $this->deal;
    }

    public function getFromStage(): ?Stage
    {
        return $this->fromStage;
    }

    public function getToStage(): ?Stage
    {
        return $this->toStage;
    }

    public function getFromName(): string
    {
        return $this->fromName;
    }

    public function getToName(): string
    {
        return $this->toName;
    }

    public function getFromSince(): ?\DateTimeInterface
    {
        return $this->fromSince;
    }

    public function getChangedAt(): \DateTimeInterface
    {
        return $this->changedAt;
    }

    public function getChangedBy(): ?int
    {
        return $this->changedBy;
    }

    /**
     * The name of the user, or of the campaign (see isByCampaign()).
     */
    public function getChangedByUser(): ?string
    {
        return $this->changedByUser;
    }

    public function isByCampaign(): bool
    {
        return null === $this->changedBy && null !== $this->changedByUser;
    }
}
