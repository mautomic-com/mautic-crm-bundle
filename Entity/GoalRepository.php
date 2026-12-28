<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Goal>
 */
class GoalRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'g';
    }

    /**
     * @param int|null $userId goals of this person only
     *
     * @return array<int, non-empty-list<Goal>> goals by person, the oldest first
     */
    public function findByUser(?int $userId = null): array
    {
        $qb = $this->createQueryBuilder('g')
            ->select('g', 'u')
            ->innerJoin('g.user', 'u')
            ->orderBy('g.since', 'ASC');
        if (null !== $userId) {
            $qb->where('u.id = :user')->setParameter('user', $userId);
        }

        $goals = [];
        foreach ($qb->getQuery()->getResult() as $goal) {
            $goals[(int) $goal->getUser()->getId()][] = $goal;
        }

        return $goals;
    }
}
