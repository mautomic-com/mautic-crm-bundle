<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<DealFile>
 */
class DealFileRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'dfi';
    }

    /**
     * Newest first.
     *
     * @return DealFile[]
     */
    public function findByDeal(int $dealId): array
    {
        return $this->findBy(['deal' => $dealId], ['addedAt' => 'DESC', 'id' => 'DESC']);
    }
}
