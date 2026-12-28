<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<TaskQueueItem>
 */
class TaskQueueItemRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'tqi';
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.itemOrder', 'ASC'],
        ];
    }

    /**
     * @return TaskQueueItem[] in the order in which they are done
     */
    public function findByQueue(TaskQueue $queue): array
    {
        $qb = $this->createQueryBuilder('tqi')
            ->addSelect('t')
            ->join('tqi.task', 't')
            ->where('tqi.queue = :queue')
            ->setParameter('queue', $queue);

        return $this->addSortOrder($qb, $queue)->getQuery()->getResult();
    }

    /**
     * The next task to do, without those snoozed until later or completed on another page.
     */
    public function getNextPendingItem(TaskQueue $queue): ?TaskQueueItem
    {
        $qb = $this->createQueryBuilder('tqi')
            ->join('tqi.task', 't')
            ->where('tqi.queue = :queue')
            ->andWhere('tqi.status = :status')
            ->andWhere('t.status = :open')
            ->andWhere('t.snoozedUntil IS NULL OR t.snoozedUntil <= :now')
            ->setParameter('queue', $queue)
            ->setParameter('status', 'pending')
            ->setParameter('open', 'open')
            ->setParameter('now', new \DateTime())
            ->setMaxResults(1);

        return $this->addSortOrder($qb, $queue)->getQuery()->getOneOrNullResult();
    }

    private function addSortOrder(QueryBuilder $qb, TaskQueue $queue): QueryBuilder
    {
        $sortOrder = $queue->getSortOrder();
        if ('priority' === $sortOrder) {
            $qb->addSelect("CASE t.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END AS HIDDEN priorityOrder")
                ->addOrderBy('priorityOrder', 'ASC');
        }
        if ('created' === $sortOrder) {
            $qb->addOrderBy('t.dateAdded', 'ASC');
        } else {
            // Tasks without a date are the last ones
            $qb->addSelect('CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN hasNoDate')
                ->addOrderBy('hasNoDate', 'ASC')
                ->addOrderBy('t.dueDate', 'ASC');
        }

        return $qb->addOrderBy('tqi.itemOrder', 'ASC');
    }

    /**
     * How many pending tasks are snoozed until later.
     */
    public function countSnoozed(int $queueId): int
    {
        return (int) $this->createQueryBuilder('tqi')
            ->select('COUNT(tqi.id)')
            ->join('tqi.task', 't')
            ->where('tqi.queue = :queueId')
            ->andWhere('tqi.status = :status')
            ->andWhere("t.status = 'open'")
            ->andWhere('t.snoozedUntil > :now')
            ->setParameter('queueId', $queueId)
            ->setParameter('status', 'pending')
            ->setParameter('now', new \DateTime())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Tasks completed on another page count as completed.
     *
     * @return array{total: int, completed: int, skipped: int, pending: int}
     */
    public function getQueueStats(int $queueId): array
    {
        $items = $this->createQueryBuilder('tqi')
            ->select("CASE WHEN tqi.status = 'pending' AND t.status = 'completed' THEN 'completed' ELSE tqi.status END AS status, COUNT(tqi.id) AS cnt")
            ->join('tqi.task', 't')
            ->where('tqi.queue = :queueId')
            ->setParameter('queueId', $queueId)
            ->groupBy('status')
            ->getQuery()
            ->getArrayResult();

        $stats = ['total' => 0, 'completed' => 0, 'skipped' => 0, 'pending' => 0];
        foreach ($items as $row) {
            $count = (int) $row['cnt'];
            $stats['total'] += $count;
            if (isset($stats[$row['status']])) {
                $stats[$row['status']] = $count;
            }
        }

        return $stats;
    }
}
