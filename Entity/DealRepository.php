<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealFilters;
use MauticPlugin\MautomicCrmBundle\Helper\ImportedRecordsTrait;
use MauticPlugin\MautomicCrmBundle\Helper\OwnRecordsTrait;

/**
 * @extends CommonRepository<Deal>
 */
class DealRepository extends CommonRepository
{
    use ImportedRecordsTrait;
    use OwnRecordsTrait;

    private const SEARCHED = ['d.name', 'dealCompany.name', 'dealContact.firstname', 'dealContact.lastname', 'dealContact.email'];

    /**
     * The currency most deals have, for a new one.
     */
    public function getUsualCurrency(): ?string
    {
        $row = $this->createQueryBuilder('d')
            ->select('d.currency, COUNT(d.id) AS HIDDEN deals')
            ->where("d.currency IS NOT NULL AND d.currency <> ''")
            ->groupBy('d.currency')
            ->orderBy('deals', 'DESC')
            ->addOrderBy('d.currency', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row['currency'] ?? null;
    }

    public function getTableAlias(): string
    {
        return 'd';
    }

    /**
     * @param array<string, mixed> $args as in Mautic, and dealFilters: DealFilters with a real owner instead of "me"
     */
    public function getEntities(array $args = [])
    {
        $alias = $this->getTableAlias();

        $q = $this->_em
            ->createQueryBuilder()
            ->select($alias)
            ->from(Deal::class, $alias, $alias.'.id');

        $this->joinListed($q);
        if (empty($args['iterable_mode'])) {
            // Whatever the list shows, or every row would ask for it
            $q->addSelect('p', 'st', 'dealOwner', 'dealContact', 'dealCompany')
                ->leftJoin($alias.'.owner', 'dealOwner');
        }

        if (($args['dealFilters'] ?? null) instanceof DealFilters) {
            $this->applyFilters($q, $args['dealFilters']);
        }

        $args       = $this->limitToOwner($q, $args);
        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    /**
     * What a list of deals can be sorted by and searched in.
     */
    private function joinListed(QueryBuilder $qb): void
    {
        $qb->leftJoin('d.category', 'c')
            ->leftJoin('d.pipeline', 'p')
            ->leftJoin('d.stage', 'st')
            ->leftJoin('d.contact', 'dealContact')
            ->leftJoin('d.company', 'dealCompany');
    }

    /**
     * IDs of all deals on the list, in its order.
     *
     * @param array<string, mixed> $args   dealFilters, filter, orderBy and orderByDir, as in getEntities()
     * @param int|null             $userId only deals of this user, or null for all
     *
     * @return int[]
     */
    public function getListIds(array $args, ?int $userId): array
    {
        $qb = $this->_em->createQueryBuilder()
            ->select('d.id')
            ->from(Deal::class, 'd');
        $this->joinListed($qb);

        if (($args['dealFilters'] ?? null) instanceof DealFilters) {
            $this->applyFilters($qb, $args['dealFilters']);
        }

        $this->addOwnerCondition($qb, $userId);
        $this->buildClauses($qb, $args);

        return $qb->addOrderBy('d.id', 'ASC')->getQuery()->getSingleColumnResult();
    }

    /**
     * IDs of published deals that match, in the given order; deals without a value in that column come last.
     *
     * @param int|null $userId only deals of this user, or null for all
     * @param string   $column of d
     *
     * @return int[]
     */
    public function findIds(DealFilters $filters, ?int $userId, ?string $search, string $column, string $direction): array
    {
        $qb = $this->_em->createQueryBuilder()
            ->select('d.id', "CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END AS HIDDEN isEmpty")
            ->from(Deal::class, 'd')
            ->where('d.isPublished = :published')
            ->setParameter('published', true)
            ->orderBy('isEmpty', 'ASC')
            ->addOrderBy($column, $direction)
            ->addOrderBy('d.id', 'DESC');

        $this->joinListed($qb);
        if (null !== $search) {
            $qb->andWhere(implode(' LIKE :search OR ', self::SEARCHED).' LIKE :search')->setParameter('search', '%'.addcslashes($search, '%_\\').'%');
        }

        $this->applyFilters($qb, $filters);
        $this->addOwnerCondition($qb, $userId);

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array{currency: string, deals: int, value: float}> the most used currency first
     */
    public function sumByCurrency(array $ids): array
    {
        $rows = $this->_em->createQueryBuilder()
            ->select("UPPER(COALESCE(d.currency, '')) AS currency, COUNT(d.id) AS deals, COALESCE(SUM(d.amount), 0) AS total")
            ->from(Deal::class, 'd')
            ->where('d.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('currency')
            ->orderBy('deals', 'DESC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'currency' => (string) $row['currency'],
            'deals'    => (int) $row['deals'],
            'value'    => (float) $row['total'],
        ], $rows);
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, Deal> by ID, with everything an export needs
     */
    public function findForExport(array $ids): array
    {
        return $this->_em->createQueryBuilder()
            ->select('d', 'p', 'st', 'o', 'co', 'c', 'lr', 'pe', 'pc')
            ->from(Deal::class, 'd', 'd.id')
            ->leftJoin('d.pipeline', 'p')
            ->leftJoin('d.stage', 'st')
            ->leftJoin('d.owner', 'o')
            ->leftJoin('d.company', 'co')
            ->leftJoin('d.contact', 'c')
            ->leftJoin('d.lostReason', 'lr')
            ->leftJoin('d.people', 'pe')
            ->leftJoin('pe.contact', 'pc')
            ->where('d.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Lets go of all entities, so that work on many deals doesn't fill up the memory.
     */
    public function detachAll(): void
    {
        $this->_em->clear();
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.dateAdded', 'DESC'],
        ];
    }

    /**
     * @param QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, self::SEARCHED);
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

    /**
     * @return Deal[]
     */
    public function getDealsForContact(int $contactId, ?int $pipelineId = null): array
    {
        $qb = $this->_em->createQueryBuilder()
            ->select('d')
            ->from(Deal::class, 'd')
            ->where(DealContactRepository::isOnDeal('d', 'contactId'))
            ->andWhere('d.isPublished = :published')
            ->setParameter('contactId', $contactId)
            ->setParameter('published', true);

        if (null !== $pipelineId) {
            $qb->andWhere('d.pipeline = :pipelineId')
                ->setParameter('pipelineId', $pipelineId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return Deal[]
     */
    public function getDealsForBoard(int $pipelineId, ?DealFilters $filters = null, ?int $userId = null): array
    {
        $qb = $this->_em->createQueryBuilder()
            ->select('d', 'st', 'c', 'co', 'o')
            ->from(Deal::class, 'd')
            ->leftJoin('d.stage', 'st')
            ->leftJoin('d.contact', 'c')
            ->leftJoin('d.company', 'co')
            ->leftJoin('d.owner', 'o')
            ->where('d.pipeline = :pipelineId')
            ->andWhere('d.isPublished = :published')
            ->setParameter('pipelineId', $pipelineId)
            ->setParameter('published', true)
            ->orderBy('st.order', 'ASC')
            ->addOrderBy('d.dateAdded', 'DESC');

        if (null !== $filters) {
            $this->applyFilters($qb, $filters);
        }

        $this->addOwnerCondition($qb, $userId);

        return $qb->getQuery()->getResult();
    }

    /**
     * Needs the deal as d and its stage as st.
     */
    private function applyFilters(QueryBuilder $qb, DealFilters $filters): void
    {
        [$from, $to] = $filters->getCloseRange();
        $conditions  = [
            'd.pipeline = :pipeline' => $filters->pipeline,
            'd.stage = :stage'       => $filters->stage,
            'st.type = :status'      => $filters->status,
            'd.owner = :owner'       => $filters->owner,
            'd.company = :company'   => $filters->company,
            'd.closeDate >= :from'   => $from,
            'd.closeDate <= :to'     => $to,
            'd.amount >= :min'       => $filters->min,
            'd.amount <= :max'       => $filters->max,
        ];
        foreach (array_filter($conditions, static fn (int|string|null $value): bool => null !== $value) as $condition => $value) {
            $qb->andWhere($condition)
                ->setParameter(substr($condition, strpos($condition, ':') + 1), $value);
        }

        if (DealFilters::UNKNOWN_SOURCE === $filters->source) {
            $qb->andWhere('d.source IS NULL');
        } elseif (null !== $filters->source) {
            $qb->andWhere('d.source = :source')->setParameter('source', $filters->source);
        }

        if (null !== $filters->stuck) {
            $this->addStuckCondition($qb);
        }

        $this->applyCustomFields($qb, $filters->cf);
    }

    public function getPipelineName(int $dealId): string
    {
        return (string) $this->createQueryBuilder('d')
            ->select('p.name')
            ->join('d.pipeline', 'p')
            ->where('d.id = :id')
            ->setParameter('id', $dealId)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_SINGLE_SCALAR);
    }

    /**
     * Only deals over the limit of their stage, see Deal::isStuck(). Needs the deal as d and its stage as st.
     */
    public function addStuckCondition(QueryBuilder $qb): void
    {
        $limits = $this->_em->createQueryBuilder()
            ->select('DISTINCT s.dayLimit')
            ->from(Stage::class, 's')
            ->where('s.dayLimit IS NOT NULL')
            ->getQuery()
            ->getSingleColumnResult();

        // Days change at midnight of the user, so every limit is a moment to compare with
        $conditions = [];
        foreach (array_map(intval(...), $limits) as $limit) {
            $conditions[] = "(st.dayLimit = {$limit} AND d.stageSince < :stuck{$limit})";
            $qb->setParameter("stuck{$limit}", new \DateTime(sprintf('today -%d days', $limit - 1)));
        }

        $qb->andWhere([] === $conditions ? '1 = 0' : implode(' OR ', $conditions))
            ->andWhere('st.type = :stuckType')
            ->setParameter('stuckType', Stage::TYPE_OPEN);
    }

    /**
     * Sources of the deals, in alphabetical order.
     *
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return string[]
     */
    public function getSourceChoices(?int $userId): array
    {
        return $this->createChoicesQueryBuilder(null, $userId)
            ->select('DISTINCT d.source')
            ->andWhere('d.source IS NOT NULL')
            ->orderBy('d.source', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * Values of custom fields are saved as text: dates as Y-m-d, yes and no as 1 and 0.
     *
     * @param array<array-key, string|array<string, string>> $filters
     */
    private function applyCustomFields(QueryBuilder $qb, array $filters): void
    {
        $fields = [] === $filters ? [] : $this->_em->createQueryBuilder()
            ->select('f.id', 'f.alias', 'f.type')
            ->from(DealField::class, 'f')
            ->where('f.alias IN (:aliases)')
            ->setParameter('aliases', array_map(strval(...), array_keys($filters)))
            ->getQuery()
            ->getArrayResult();

        foreach ($fields as ['id' => $id, 'alias' => $alias, 'type' => $type]) {
            $filter     = $filters[$alias];
            $value      = "fv{$id}.value";
            $conditions = [];
            if (is_array($filter)) {
                $conditions[] = "{$value} <> ''";
                foreach (['from' => '>=', 'to' => '<='] as $limit => $operator) {
                    if (isset($filter[$limit])) {
                        $asNumber     = 'number' === $type ? ' + 0' : '';
                        $conditions[] = "{$value}{$asNumber} {$operator} :cf{$id}{$limit}{$asNumber}";
                        $qb->setParameter("cf{$id}{$limit}", $filter[$limit]);
                    }
                }
            } elseif (in_array($type, ['text', 'textarea'], true)) {
                $conditions[] = "{$value} LIKE :cf{$id}";
                $qb->setParameter("cf{$id}", '%'.addcslashes($filter, '%_\\').'%');
            } else {
                $conditions[] = "{$value} = :cf{$id}";
                $qb->setParameter("cf{$id}", $filter);
            }

            $qb->andWhere(sprintf(
                'EXISTS (SELECT fv%1$d.id FROM %2$s fv%1$d WHERE fv%1$d.deal = d.id AND fv%1$d.field = %1$d AND %3$s)',
                $id,
                DealFieldValue::class,
                implode(' AND ', $conditions)
            ));
        }
    }

    /**
     * @param int|null $userId only deals of this user, or null for all
     */
    public function countDealsForBoard(int $pipelineId, ?int $userId = null): int
    {
        return (int) $this->createChoicesQueryBuilder($pipelineId, $userId)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Owners to filter by, by ID: those of the deals on a board, or of all deals on the list.
     *
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return array<int, string>
     */
    public function getOwnerChoices(?int $pipelineId = null, ?int $userId = null): array
    {
        $rows = $this->createChoicesQueryBuilder($pipelineId, $userId)
            ->select('DISTINCT o.id, o.firstName, o.lastName')
            ->innerJoin('d.owner', 'o')
            ->orderBy('o.firstName', 'ASC')
            ->addOrderBy('o.lastName', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): string => trim($row['firstName'].' '.$row['lastName']),
            array_column($rows, null, 'id')
        );
    }

    /**
     * Companies to filter by, by ID: those of the deals on a board, or of all deals on the list.
     *
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return array<int, string>
     */
    public function getCompanyChoices(?int $pipelineId = null, ?int $userId = null): array
    {
        $rows = $this->createChoicesQueryBuilder($pipelineId, $userId)
            ->select('DISTINCT co.id, co.name')
            ->innerJoin('d.company', 'co')
            ->orderBy('co.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (?string $name): string => (string) $name, array_column($rows, 'name', 'id'));
    }

    /**
     * The board has only published deals, the list has all of them.
     */
    private function createChoicesQueryBuilder(?int $pipelineId, ?int $userId = null): QueryBuilder
    {
        $qb = $this->_em->createQueryBuilder()->from(Deal::class, 'd');

        if (null !== $pipelineId) {
            $qb->andWhere('d.pipeline = :pipelineId')
                ->andWhere('d.isPublished = :published')
                ->setParameter('pipelineId', $pipelineId)
                ->setParameter('published', true);
        }

        $this->addOwnerCondition($qb, $userId);

        return $qb;
    }

    /**
     * Published deals the contact is on, open ones first.
     *
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return Deal[]
     */
    public function findForContactPage(int $contactId, ?int $userId = null): array
    {
        return $this->findLinked('contact', $contactId, $userId);
    }

    /**
     * Published deals of a company, open ones first.
     *
     * @param int|null $userId only deals of this user, or null for all
     *
     * @return Deal[]
     */
    public function findForCompanyPage(int $companyId, ?int $userId = null): array
    {
        return $this->findLinked('company', $companyId, $userId);
    }

    /**
     * @param int|null $userId only deals of this user, or null for all
     */
    public function countOpenDealsForContact(int $contactId, ?int $userId = null): int
    {
        return $this->countOpenLinked('contact', $contactId, $userId);
    }

    /**
     * @param int|null $userId only deals of this user, or null for all
     */
    public function countOpenDealsForCompany(int $companyId, ?int $userId = null): int
    {
        return $this->countOpenLinked('company', $companyId, $userId);
    }

    /**
     * The deal that campaigns work with.
     *
     * @param int|null $pipelineId only deals in this pipeline, or null for all
     */
    public function findNewestOpenForContact(int $contactId, ?int $pipelineId = null): ?Deal
    {
        $qb = $this->createLinkedQueryBuilder('contact', $contactId, null)
            ->andWhere('st.type = :open')
            ->setParameter('open', 'open')
            ->orderBy('d.dateAdded', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->setMaxResults(1);

        if (null !== $pipelineId) {
            $qb->andWhere('d.pipeline = :pipelineId')
                ->setParameter('pipelineId', $pipelineId);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * @param 'contact'|'company' $link
     *
     * @return Deal[]
     */
    private function findLinked(string $link, int $id, ?int $userId): array
    {
        return $this->createLinkedQueryBuilder($link, $id, $userId)
            ->addSelect('st', 'p', 'o', 'c')
            ->addSelect("CASE WHEN st.type = 'open' THEN 0 ELSE 1 END AS HIDDEN isClosed")
            ->leftJoin('d.pipeline', 'p')
            ->leftJoin('d.owner', 'o')
            ->leftJoin('d.contact', 'c')
            ->orderBy('isClosed', 'ASC')
            ->addOrderBy('d.dateAdded', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param 'contact'|'company' $link
     */
    private function countOpenLinked(string $link, int $id, ?int $userId): int
    {
        return (int) $this->createLinkedQueryBuilder($link, $id, $userId)
            ->select('COUNT(d.id)')
            ->andWhere('st.type = :open')
            ->setParameter('open', 'open')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param 'contact'|'company' $link
     */
    private function createLinkedQueryBuilder(string $link, int $id, ?int $userId): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.stage', 'st')
            ->where('contact' === $link ? DealContactRepository::isOnDeal('d', 'linkedId') : 'd.company = :linkedId')
            ->andWhere('d.isPublished = :published')
            ->setParameter('linkedId', $id)
            ->setParameter('published', true);

        $this->addOwnerCondition($qb, $userId);

        return $qb;
    }
}
