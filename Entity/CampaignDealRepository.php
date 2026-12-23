<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<CampaignDeal>
 */
class CampaignDealRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'cd';
    }

    public function findEntry(int $campaignId, int $contactId, int $rotation): ?CampaignDeal
    {
        return $this->findOneBy(['campaign' => $campaignId, 'contact' => $contactId, 'rotation' => $rotation]);
    }
}
