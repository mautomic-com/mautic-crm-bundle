<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<LostReason>
 */
class LostReasonRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'lr';
    }

    /**
     * Reasons to choose from. The reason a deal already has stays available when it was unpublished later.
     */
    public function createChoicesQueryBuilder(?LostReason $current = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('lr')
            ->where('lr.isPublished = :published')
            ->setParameter('published', true)
            ->orderBy('lr.order', 'ASC')
            ->addOrderBy('lr.name', 'ASC');

        if (null !== $current) {
            $qb->orWhere('lr.id = :current')
                ->setParameter('current', $current->getId());
        }

        return $qb;
    }

    /**
     * Without any published reason nobody could close a deal as lost, so then none is asked for.
     */
    public function hasChoices(): bool
    {
        return $this->count(['isPublished' => true]) > 0;
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.order', 'ASC'],
        ];
    }

    /**
     * @param QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, ['lr.name']);
    }

    /**
     * @param QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addSearchCommandWhereClause($q, $filter): array
    {
        return $this->addStandardSearchCommandWhereClause($q, $filter);
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        return $this->getStandardSearchCommands();
    }
}
