<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use MauticPlugin\MautomicCrmBundle\Helper\ImportedRecordsTrait;
use MauticPlugin\MautomicCrmBundle\Helper\OwnRecordsTrait;

/**
 * @extends CommonRepository<Task>
 */
class TaskRepository extends CommonRepository
{
    use ImportedRecordsTrait;
    use OwnRecordsTrait;

    /** Tabs of the task list, the first one is open at first */
    public const SHOW = ['open', 'mine', 'overdue', 'completed'];

    /**
     * Tasks that match, the earliest due first and those without a date last.
     *
     * @param array{status?: string, from?: \DateTime, until?: \DateTime, owner?: int, deal?: int} $filters
     * @param int|null                                                                             $userId  only tasks of this user, or null for all
     *
     * @return array{int, Task[]} number of all of them, and one page
     */
    public function search(array $filters, ?int $userId, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('t')->where('t.isPublished = :published')->setParameter('published', true);
        foreach (['status' => 't.status = :status', 'from' => 't.dueDate >= :from', 'until' => 't.dueDate < :until', 'owner' => 't.owner = :owner', 'deal' => 't.deal = :deal'] as $name => $condition) {
            if (isset($filters[$name])) {
                $qb->andWhere($condition)->setParameter($name, $filters[$name]);
            }
        }
        $this->addOwnerCondition($qb, $userId);

        $total = (int) (clone $qb)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        $tasks = $qb->select('t', 'd', 'c', 'o', 'CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN isEmpty')
            ->leftJoin('t.deal', 'd')
            ->leftJoin('t.contact', 'c')
            ->leftJoin('t.owner', 'o')
            ->orderBy('isEmpty', 'ASC')
            ->addOrderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return [$total, $tasks];
    }

    /**
     * @param int[]    $dealIds
     * @param int|null $userId  only tasks of this user, or null for all
     *
     * @return array<int, int> number of open tasks by the ID of the deal
     */
    public function countOpenByDeal(array $dealIds, ?int $userId): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.deal) AS deal, COUNT(t.id) AS cnt')
            ->where('t.deal IN (:deals)')
            ->andWhere('t.isPublished = :published')
            ->andWhere('t.status = :status')
            ->setParameter('deals', $dealIds)
            ->setParameter('published', true)
            ->setParameter('status', 'open')
            ->groupBy('t.deal');
        $this->addOwnerCondition($qb, $userId);

        return array_map(intval(...), array_column($qb->getQuery()->getArrayResult(), 'cnt', 'deal'));
    }

    /**
     * @param array<string, mixed> $args
     */
    public function getEntities(array $args = [])
    {
        $alias = $this->getTableAlias();
        $qb    = $this->_em->createQueryBuilder()
            ->select($alias)
            ->from(Task::class, $alias, $alias.'.id');

        $qb->leftJoin($alias.'.owner', 'o')
            ->leftJoin($alias.'.deal', 'd')
            ->leftJoin($alias.'.contact', 'c');
        if (empty($args['iterable_mode'])) {
            $qb->addSelect('o', 'd', 'c');
        }

        if (isset($args['taskShow'])) {
            $this->addShownCondition($qb, $args['taskShow'], $args['taskUser']);
        }

        if ('t.dueDate' === ($args['orderBy'] ?? null)) {
            // Tasks without a date come last, whatever the direction
            $qb->addSelect('CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN hasNoDate')->orderBy('hasNoDate', 'ASC');
        }

        $args       = $this->limitToOwner($qb, $args);
        $args['qb'] = $qb;

        return parent::getEntities($args);
    }

    private function addShownCondition(QueryBuilder $qb, string $show, int $userId): void
    {
        $qb->andWhere('t.status = :shownStatus')->setParameter('shownStatus', 'completed' === $show ? 'completed' : 'open');
        if ('mine' === $show) {
            $qb->andWhere('t.owner = :shownOwner')->setParameter('shownOwner', $userId);
        }
        if ('overdue' === $show) {
            $qb->andWhere('t.dueDate < :shownNow')->setParameter('shownNow', new \DateTime());
        }
    }

    public function getTableAlias(): string
    {
        return 't';
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.dueDate', 'ASC'],
        ];
    }

    /**
     * @param QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q
     *
     * @return array{string, array<mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, ['t.title', 'd.name', 'c.firstname', 'c.lastname', 'c.email']);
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
     * @return Task[]
     */
    public function findByDeal(int $dealId): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.deal = :dealId')
            ->setParameter('dealId', $dealId)
            ->orderBy('t.dueDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Task[]
     */
    public function findTasksNeedingReminder(\DateTimeInterface $now): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('o', 'd', 'c')
            // Without an owner there is nobody to remind yet
            ->join('t.owner', 'o')
            ->leftJoin('t.deal', 'd')
            ->leftJoin('t.contact', 'c')
            ->where('t.reminderDate IS NOT NULL')
            ->andWhere('t.reminderDate <= :now')
            ->andWhere('t.reminderSent = :notSent')
            ->andWhere('t.status = :open')
            ->setParameter('now', $now)
            ->setParameter('notSent', false)
            ->setParameter('open', 'open')
            ->orderBy('t.reminderDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Marks the reminder as sent, before it is sent: two cron jobs at the same time must not send it twice.
     *
     * @return bool false when another process has done it
     */
    public function claimReminder(Task $task): bool
    {
        return 1 === $this->getEntityManager()->createQueryBuilder()
            ->update(Task::class, 't')
            ->set('t.reminderSent', ':sent')
            ->where('t.id = :id')
            ->andWhere('t.reminderSent = :notSent')
            ->setParameter('sent', true)
            ->setParameter('notSent', false)
            ->setParameter('id', $task->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Open tasks assigned to the user and due in the period, the earliest first.
     *
     * @param \DateTime|null $from    included; null for no limit
     * @param \DateTime      $until   not included
     * @param \DateTime|null $awakeAt without tasks snoozed until later than this; null for all
     *
     * @return Task[]
     */
    public function findOpenDue(int $ownerId, ?\DateTime $from, \DateTime $until, ?int $limit = null, ?\DateTime $awakeAt = null): array
    {
        return $this->createOpenDueQuery($ownerId, $from, $until, $awakeAt)
            ->addSelect('d', 'c')
            ->leftJoin('t.deal', 'd')
            ->leftJoin('t.contact', 'c')
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countOpenDue(int $ownerId, ?\DateTime $from, \DateTime $until, ?\DateTime $awakeAt = null): int
    {
        return (int) $this->createOpenDueQuery($ownerId, $from, $until, $awakeAt)
            ->select('COUNT(t.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function createOpenDueQuery(int $ownerId, ?\DateTime $from, \DateTime $until, ?\DateTime $awakeAt): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :ownerId')
            ->andWhere('t.status = :open')
            ->andWhere('t.dueDate < :until')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('open', 'open')
            ->setParameter('until', $until);

        if (null !== $from) {
            $qb->andWhere('t.dueDate >= :from')
                ->setParameter('from', $from);
        }

        if (null !== $awakeAt) {
            $qb->andWhere('t.snoozedUntil IS NULL OR t.snoozedUntil <= :awakeAt')
                ->setParameter('awakeAt', $awakeAt);
        }

        return $qb;
    }

    /**
     * Open tasks linked to the contact directly or through a deal; tasks without a due date come last.
     *
     * @param int|null $userId only tasks of this user, or null for all
     *
     * @return Task[]
     */
    public function findOpenTasksForContact(int $contactId, ?int $userId = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->addSelect('d', 'o')
            ->addSelect('CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN noDueDate')
            ->leftJoin('t.deal', 'd')
            ->leftJoin('t.owner', 'o')
            ->where('t.contact = :contactId OR '.DealContactRepository::isOnDeal('d', 'contactId'))
            ->andWhere('t.status = :open')
            ->setParameter('contactId', $contactId)
            ->setParameter('open', 'open')
            ->orderBy('noDueDate', 'ASC')
            ->addOrderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.id', 'ASC');

        $this->addOwnerCondition($qb, $userId);

        return $qb->getQuery()->getResult();
    }
}
