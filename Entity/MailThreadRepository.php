<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<MailThread>
 */
class MailThreadRepository extends CommonRepository
{
    public const OPEN       = 'open';
    public const MINE       = 'mine';
    public const UNASSIGNED = 'unassigned';
    public const DONE       = 'done';

    /** What the inbox can show, the first one by default */
    public const SHOW = [self::OPEN, self::MINE, self::UNASSIGNED, self::DONE];

    public function getTableAlias(): string
    {
        return 'mt';
    }

    /**
     * A search looks in all conversations, also in those that are done.
     *
     * @return Paginator<MailThread> the newest first
     */
    public function findForInbox(string $show, int $userId, string $search, int $page, int $limit): Paginator
    {
        $qb = $this->createQueryBuilder('mt')
            ->select('mt, mb, o, c, d')
            ->innerJoin('mt.mailbox', 'mb')
            ->leftJoin('mt.owner', 'o')
            ->leftJoin('mt.contact', 'c')
            ->leftJoin('mt.deal', 'd')
            ->orderBy('mt.lastMessageAt', 'DESC')
            ->addOrderBy('mt.id', 'DESC')
            ->setFirstResult(max(0, $page - 1) * $limit)
            ->setMaxResults($limit);
        if ('' === $search) {
            $this->filter($qb, $show, $userId);
        }

        foreach (preg_split('/\s+/u', $search, 5, PREG_SPLIT_NO_EMPTY) ?: [] as $i => $word) {
            $found = $this->_em->createQueryBuilder()
                ->select('1')
                ->from(MailMessage::class, "mm{$i}")
                ->where("mm{$i}.thread = mt")
                ->andWhere("mm{$i}.text LIKE :word{$i}");
            $qb->andWhere("mt.subject LIKE :word{$i} OR mt.personName LIKE :word{$i} OR mt.personEmail LIKE :word{$i} OR EXISTS ({$found->getDQL()})")
                ->setParameter("word{$i}", '%'.addcslashes($word, '%_\\').'%');
        }

        return new Paginator($qb, false);
    }

    /**
     * @return array<string, int> how many open conversations each list has
     */
    public function countOpen(int $userId): array
    {
        $counts = [];
        foreach ([self::OPEN, self::MINE, self::UNASSIGNED] as $show) {
            $qb = $this->createQueryBuilder('mt')->select('COUNT(mt.id)');
            $this->filter($qb, $show, $userId);
            $counts[$show] = (int) $qb->getQuery()->getSingleScalarResult();
        }

        return $counts;
    }

    private function filter(QueryBuilder $qb, string $show, int $userId): void
    {
        $qb->andWhere('mt.status = :status')
            ->setParameter('status', self::DONE === $show ? MailThread::DONE : MailThread::OPEN);

        if (self::MINE === $show) {
            $qb->andWhere('mt.owner = :user')->setParameter('user', $userId);
        } elseif (self::UNASSIGNED === $show) {
            $qb->andWhere('mt.owner IS NULL');
        }
    }

    /**
     * @return MailThread[] the newest first
     */
    public function findByContact(int $contactId, int $limit): array
    {
        return $this->findBy(['contact' => $contactId], ['lastMessageAt' => 'DESC'], $limit);
    }

    /**
     * Conversations of this address that have no contact yet.
     *
     * @return MailThread[]
     */
    public function findWithoutContact(string $email): array
    {
        return $this->findBy(['personEmail' => $email, 'contact' => null]);
    }
}
