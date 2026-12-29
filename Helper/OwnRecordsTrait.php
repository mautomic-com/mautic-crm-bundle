<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Doctrine\ORM\QueryBuilder;

/**
 * For repositories of records with an owner: a record belongs to its owner, or to whoever created it when nobody owns it.
 *
 * getPermissionUser() of the entity says the same about one record.
 */
trait OwnRecordsTrait
{
    /**
     * Mautic's lists and API limit a user without "view other" to the records that user created. Use the owner instead.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function limitToOwner(QueryBuilder $qb, array $args): array
    {
        foreach ($args['filter']['force'] ?? [] as $key => $filter) {
            if ($this->getTableAlias().'.createdBy' === ($filter['column'] ?? null) && 'eq' === ($filter['expr'] ?? null)) {
                unset($args['filter']['force'][$key]);
                $this->addOwnerCondition($qb, (int) $filter['value']);
            }
        }

        return $args;
    }

    /**
     * The search command "is:mine" means the owner, like "Only mine" and "Mine" on the lists. In Mautic it is the creator.
     *
     * @param QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{mixed, array<mixed>}
     */
    private function addOwnerSearchCommand($q, object $filter): array
    {
        $command = 'mautic.core.searchcommand.ismine';
        if (!\in_array($filter->command, [$this->translator->trans($command), $this->translator->trans($command, [], null, 'en_US')], true)) {
            return $this->addStandardSearchCommandWhereClause($q, $filter);
        }

        $name   = $this->generateRandomParameterName();
        $column = $q instanceof QueryBuilder ? "IDENTITY({$this->getTableAlias()}.owner)" : $this->getTableAlias().'.owner_id';
        $expr   = $filter->not
            ? $q->expr()->neq("COALESCE({$column}, 0)", ':'.$name)
            : $q->expr()->eq($column, ':'.$name);

        return [$expr, [$name => $this->currentUser->getId()]];
    }

    /**
     * For a query with the usual alias of this table.
     *
     * @param int|null $userId only records of this user, or null for all
     */
    public function addOwnerCondition(QueryBuilder $qb, ?int $userId): void
    {
        if (null === $userId) {
            return;
        }

        $alias = $this->getTableAlias();
        $qb->andWhere("COALESCE(IDENTITY({$alias}.owner), {$alias}.createdBy) = :recordsOfUser")
            ->setParameter('recordsOfUser', $userId);
    }
}
