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
