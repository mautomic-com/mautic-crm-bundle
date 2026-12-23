<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<DealStageChange>
 */
class DealStageChangeRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'dsc';
    }

    /**
     * Newest first.
     *
     * @return DealStageChange[]
     */
    public function findByDeal(int $dealId): array
    {
        return $this->findBy(['deal' => $dealId], ['changedAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * Whether a campaign has made this move since a person last moved the deal.
     */
    public function hasCampaignMoved(int $dealId, int $fromStageId, int $toStageId): bool
    {
        // Newest first, up to the last move of a person
        foreach ($this->findBy(['deal' => $dealId], ['id' => 'DESC']) as $change) {
            if (null !== $change->getChangedBy()) {
                return false;
            }
            if ($change->isByCampaign() && $change->getFromStage()?->getId() === $fromStageId && $change->getToStage()?->getId() === $toStageId) {
                return true;
            }
        }

        return false;
    }
}
