<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<AccessKey>
 */
class AccessKeyRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'ak';
    }

    /**
     * @param int|null $userId keys of this person only, or null for all
     *
     * @return AccessKey[] the newest first
     */
    public function findForPage(?int $userId): array
    {
        $qb = $this->createQueryBuilder('ak')
            ->select('ak', 'u')
            ->innerJoin('ak.user', 'u')
            ->orderBy('ak.id', 'DESC');
        if (null !== $userId) {
            $qb->where('u.id = :user')->setParameter('user', $userId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Straight in the database, so that reading the CRM saves nothing else. Once a minute is enough.
     */
    public function markUsed(AccessKey $key): void
    {
        $now = new \DateTime();
        if (null !== $key->getLastUsedAt() && $key->getLastUsedAt()->getTimestamp() > $now->getTimestamp() - 60) {
            return;
        }

        $this->_em->createQueryBuilder()
            ->update(AccessKey::class, 'ak')
            ->set('ak.lastUsedAt', ':now')
            ->where('ak.id = :id')
            ->setParameter('now', $now, 'datetime')
            ->setParameter('id', $key->getId())
            ->getQuery()
            ->execute();
    }
}
