<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<DealView>
 */
class DealViewRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'dv';
    }

    /**
     * The user's own views and the ones shared by others.
     *
     * @return DealView[]
     */
    public function findForUser(int $userId): array
    {
        return $this->createQueryBuilder('dv')
            ->where('dv.createdBy = :userId')
            ->orWhere('dv.isShared = :shared')
            ->setParameter('userId', $userId)
            ->setParameter('shared', true)
            ->orderBy('dv.name', 'ASC')
            ->addOrderBy('dv.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
