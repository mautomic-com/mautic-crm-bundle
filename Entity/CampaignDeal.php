<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\LeadBundle\Entity\Lead;

/**
 * The deal that brought a contact into a campaign, so the campaign's actions work with that deal.
 */
class CampaignDeal
{
    private ?int $id = null;

    private ?Deal $deal;

    /**
     * @param int $rotation how many times the contact has started the campaign, as Mautic counts it
     */
    public function __construct(
        private Campaign $campaign,
        private Lead $contact,
        private int $rotation,
        Deal $deal,
    ) {
        $this->deal = $deal;
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_campaign_deals')
            ->setCustomRepositoryClass(CampaignDealRepository::class)
            ->addUniqueConstraint(['campaign_id', 'contact_id', 'rotation'], 'mautomic_campaign_deal_uniq');

        $builder->addId();

        $builder->createManyToOne('campaign', Campaign::class)
            ->addJoinColumn('campaign_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->createManyToOne('contact', Lead::class)
            ->addJoinColumn('contact_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->addField('rotation', 'integer');

        // Kept without the deal after it is deleted, so the campaign doesn't take another one instead
        $builder->createManyToOne('deal', Deal::class)
            ->addJoinColumn('deal_id', 'id', true, false, 'SET NULL')
            ->build();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCampaign(): Campaign
    {
        return $this->campaign;
    }

    public function getContact(): Lead
    {
        return $this->contact;
    }

    public function getRotation(): int
    {
        return $this->rotation;
    }

    public function getDeal(): ?Deal
    {
        return $this->deal;
    }

    public function setDeal(Deal $deal): self
    {
        $this->deal = $deal;

        return $this;
    }
}
