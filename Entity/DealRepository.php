<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use MauticPlugin\MautomicCrmBundle\Helper\BoardFilters;

/**
 * @extends CommonRepository<Deal>
 */
class DealRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'd';
    }

    public function getEntities(array $args = [])
    {
        $alias = $this->getTableAlias();

        $q = $this->_em
            ->createQueryBuilder()
            ->select($alias)
            ->from(Deal::class, $alias, $alias.'.id');

        if (empty($args['iterable_mode'])) {
            $q->leftJoin($alias.'.category', 'c');
            $q->leftJoin($alias.'.pipeline', 'p');
            $q->leftJoin($alias.'.stage', 'st');
        }

        $args['qb'] = $q;

        return parent::getEntities($args);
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
        return $this->addStandardCatchAllWhereClause($q, $filter, ['d.name']);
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
     * @return Deal[]
     */
    public function getDealsForBoard(int $pipelineId, ?BoardFilters $filters = null): array
    {
        $qb = $this->_em->createQueryBuilder()
            ->select('d', 'st', 'c', 'o')
            ->from(Deal::class, 'd')
            ->leftJoin('d.stage', 'st')
            ->leftJoin('d.contact', 'c')
            ->leftJoin('d.owner', 'o')
            ->where('d.pipeline = :pipelineId')
            ->andWhere('d.isPublished = :published')
            ->setParameter('pipelineId', $pipelineId)
            ->setParameter('published', true)
            ->orderBy('st.order', 'ASC')
            ->addOrderBy('d.dateAdded', 'DESC');

        if (null !== $filters) {
            [$from, $to] = $filters->getCloseRange();
            $conditions  = [
                'd.owner = :owner'      => $filters->owner,
                'd.company = :company'  => $filters->company,
                'd.closeDate >= :from'  => $from,
                'd.closeDate <= :to'    => $to,
                'd.amount >= :min'      => $filters->min,
                'd.amount <= :max'      => $filters->max,
            ];
            foreach (array_filter($conditions, static fn (int|string|null $value): bool => null !== $value) as $condition => $value) {
                $qb->andWhere($condition)
                    ->setParameter(substr($condition, strpos($condition, ':') + 1), $value);
            }
        }

        return $qb->getQuery()->getResult();
    }

    public function countDealsForBoard(int $pipelineId): int
    {
        return (int) $this->createBoardChoicesQueryBuilder($pipelineId)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Owners of the deals on a board, by ID.
     *
     * @return array<int, string>
     */
    public function getBoardOwners(int $pipelineId): array
    {
        $rows = $this->createBoardChoicesQueryBuilder($pipelineId)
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
     * Companies of the deals on a board, by ID.
     *
     * @return array<int, string>
     */
    public function getBoardCompanies(int $pipelineId): array
    {
        $rows = $this->createBoardChoicesQueryBuilder($pipelineId)
            ->select('DISTINCT co.id, co.name')
            ->innerJoin('d.company', 'co')
            ->orderBy('co.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (?string $name): string => (string) $name, array_column($rows, 'name', 'id'));
    }

    private function createBoardChoicesQueryBuilder(int $pipelineId): QueryBuilder
    {
        return $this->_em->createQueryBuilder()
            ->from(Deal::class, 'd')
            ->where('d.pipeline = :pipelineId')
            ->andWhere('d.isPublished = :published')
            ->setParameter('pipelineId', $pipelineId)
            ->setParameter('published', true);
    }

    /**
     * Published deals the contact is on, open ones first.
     *
     * @param int|null $createdBy only deals created by this user, or null for all
     *
     * @return Deal[]
     */
    public function findForContactPage(int $contactId, ?int $createdBy = null): array
    {
        return $this->findLinked('contact', $contactId, $createdBy);
    }

    /**
     * Published deals of a company, open ones first.
     *
     * @param int|null $createdBy only deals created by this user, or null for all
     *
     * @return Deal[]
     */
    public function findForCompanyPage(int $companyId, ?int $createdBy = null): array
    {
        return $this->findLinked('company', $companyId, $createdBy);
    }

    /**
     * @param int|null $createdBy only deals created by this user, or null for all
     */
    public function countOpenDealsForContact(int $contactId, ?int $createdBy = null): int
    {
        return $this->countOpenLinked('contact', $contactId, $createdBy);
    }

    /**
     * @param int|null $createdBy only deals created by this user, or null for all
     */
    public function countOpenDealsForCompany(int $companyId, ?int $createdBy = null): int
    {
        return $this->countOpenLinked('company', $companyId, $createdBy);
    }

    /**
     * @param 'contact'|'company' $link
     *
     * @return Deal[]
     */
    private function findLinked(string $link, int $id, ?int $createdBy): array
    {
        return $this->createLinkedQueryBuilder($link, $id, $createdBy)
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
    private function countOpenLinked(string $link, int $id, ?int $createdBy): int
    {
        return (int) $this->createLinkedQueryBuilder($link, $id, $createdBy)
            ->select('COUNT(d.id)')
            ->andWhere('st.type = :open')
            ->setParameter('open', 'open')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param 'contact'|'company' $link
     */
    private function createLinkedQueryBuilder(string $link, int $id, ?int $createdBy): QueryBuilder
    {
        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.stage', 'st')
            ->where('contact' === $link ? DealContactRepository::isOnDeal('d', 'linkedId') : 'd.company = :linkedId')
            ->andWhere('d.isPublished = :published')
            ->setParameter('linkedId', $id)
            ->setParameter('published', true);

        if (null !== $createdBy) {
            $qb->andWhere('d.createdBy = :createdBy')
                ->setParameter('createdBy', $createdBy);
        }

        return $qb;
    }
}
