<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Note>
 */
class NoteRepository extends CommonRepository
{
    /**
     * Notes that match, the newest first.
     *
     * @param array{search?: string, type?: string, deal?: int, since?: \DateTime} $filters
     * @param int|null                                                             $createdBy only notes of this user, or null for all
     *
     * @return array{int, Note[]} number of all of them, and one page
     */
    public function search(array $filters, ?int $createdBy, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('n')->where('n.isPublished = :published')->setParameter('published', true);
        if (isset($filters['search'])) {
            $filters['search'] = '%'.addcslashes($filters['search'], '%_\\').'%';
        }
        if (null !== $createdBy) {
            $filters['author'] = $createdBy;
        }
        foreach (['search' => 'n.text LIKE :search', 'type' => 'n.type = :type', 'deal' => 'n.deal = :deal', 'since' => 'n.dateAdded >= :since', 'author' => 'n.createdBy = :author'] as $name => $condition) {
            if (isset($filters[$name])) {
                $qb->andWhere($condition)->setParameter($name, $filters[$name]);
            }
        }

        $total = (int) (clone $qb)->select('COUNT(n.id)')->getQuery()->getSingleScalarResult();
        $notes = $qb->select('n', 'd', 'c')
            ->leftJoin('n.deal', 'd')
            ->leftJoin('n.contact', 'c')
            ->orderBy('n.dateAdded', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return [$total, $notes];
    }

    /**
     * @param int[]    $dealIds
     * @param int|null $createdBy only notes of this user, or null for all
     *
     * @return array<int, \DateTimeInterface> when the newest note was added, by the ID of the deal
     */
    public function getLatestByDeal(array $dealIds, ?int $createdBy): array
    {
        $qb = $this->createQueryBuilder('n')
            ->select('IDENTITY(n.deal) AS deal, MAX(n.dateAdded) AS latest')
            ->where('n.deal IN (:deals)')
            ->andWhere('n.isPublished = :published')
            ->setParameter('deals', $dealIds)
            ->setParameter('published', true)
            ->groupBy('n.deal');
        if (null !== $createdBy) {
            $qb->andWhere('n.createdBy = :author')->setParameter('author', $createdBy);
        }

        // MAX() gives the text from the database, which is in UTC
        $zone = new \DateTimeZone(date_default_timezone_get());

        return array_map(
            static fn (string $latest): \DateTimeInterface => (new \DateTimeImmutable($latest, new \DateTimeZone('UTC')))->setTimezone($zone),
            array_column($qb->getQuery()->getArrayResult(), 'latest', 'deal')
        );
    }

    /**
     * @param list<string> $externalIds
     *
     * @return array<array-key, list<array{id: int, user: int, deal: int}>> notes by the ID in small letters
     */
    public function findImportedNotes(array $externalIds): array
    {
        $rows = $this->createQueryBuilder('n')
            ->select('n.id', 'n.externalId', 'n.createdBy AS user', 'IDENTITY(n.deal) AS deal')
            ->where('n.externalId IN (:ids)')
            ->setParameter('ids', $externalIds)
            ->orderBy('n.id')
            ->getQuery()
            ->getArrayResult();
        $notes = [];
        foreach ($rows as $row) {
            $notes[mb_strtolower($row['externalId'])][] = ['id' => (int) $row['id'], 'user' => (int) $row['user'], 'deal' => (int) $row['deal']];
        }

        return $notes;
    }

    /**
     * Notes that no page would show without these deals, because they aren't about a contact either.
     *
     * @param int[] $dealIds
     *
     * @return int[]
     */
    public function findOnlyOnDeals(array $dealIds): array
    {
        return $this->findIds('IDENTITY(n.deal) IN (:ids) AND n.contact IS NULL', $dealIds);
    }

    /**
     * Notes that no page would show without this contact, because they aren't on a deal either.
     *
     * @return int[]
     */
    public function findOnlyOnContact(int $contactId): array
    {
        return $this->findIds('IDENTITY(n.contact) IN (:ids) AND n.deal IS NULL', [$contactId]);
    }

    /**
     * Notes that no page shows: their deal and contact were deleted.
     *
     * @return int[]
     */
    public function findWithoutPlace(): array
    {
        return $this->findIds('n.deal IS NULL AND n.contact IS NULL');
    }

    /**
     * @param int[] $ids
     */
    public function deleteByIds(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->_em->createQueryBuilder()
                ->delete(Note::class, 'n')
                ->where('n.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->execute();
        }
    }

    /**
     * @param int[]|null $ids
     *
     * @return int[]
     */
    private function findIds(string $condition, ?array $ids = null): array
    {
        $qb = $this->createQueryBuilder('n')->select('n.id')->where($condition);
        if (null !== $ids) {
            $qb->setParameter('ids', $ids);
        }

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    public function getTableAlias(): string
    {
        return 'n';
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
     * @param \Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, ['n.text']);
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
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
     * Return notes directly linked to the deal, plus notes linked to the deal's contact
     * but not directly to any deal (AC-7).
     *
     * @return Note[]
     */
    public function findByDeal(int $dealId, ?int $contactId = null): array
    {
        $qb = $this->createQueryBuilder('n');

        if (null !== $contactId) {
            $qb->where(
                $qb->expr()->orX(
                    $qb->expr()->eq('n.deal', ':dealId'),
                    $qb->expr()->andX(
                        $qb->expr()->eq('n.contact', ':contactId'),
                        $qb->expr()->isNull('n.deal')
                    )
                )
            )
            ->setParameter('dealId', $dealId)
            ->setParameter('contactId', $contactId);
        } else {
            $qb->where('n.deal = :dealId')
                ->setParameter('dealId', $dealId);
        }

        return $qb->orderBy('n.dateAdded', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Newest notes linked to the contact directly or through a deal.
     *
     * @param int|null $createdBy only notes created by this user, or null for all
     *
     * @return Note[]
     */
    public function findLatestForContact(int $contactId, ?int $createdBy, int $limit): array
    {
        $qb = $this->createQueryBuilder('n')
            ->addSelect('d')
            ->leftJoin('n.deal', 'd')
            ->where('n.contact = :contactId OR '.DealContactRepository::isOnDeal('d', 'contactId'))
            ->setParameter('contactId', $contactId)
            ->orderBy('n.dateAdded', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $createdBy) {
            $qb->andWhere('n.createdBy = :createdBy')
                ->setParameter('createdBy', $createdBy);
        }

        return $qb->getQuery()->getResult();
    }
}
