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
}
