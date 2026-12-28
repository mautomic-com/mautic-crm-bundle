<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Import>
 */
class ImportRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'im';
    }

    /**
     * @return Import[] the newest first
     */
    public function findLatest(int $userId, int $limit): array
    {
        return $this->findBy(['addedBy' => $userId], ['id' => 'DESC'], $limit);
    }

    /**
     * @return Import[] files of the move from HubSpot by whoever, the newest first
     */
    public function findHubSpot(string $type): array
    {
        return array_values(array_filter(
            $this->findBy(['type' => $type], ['id' => 'DESC']),
            static fn (Import $import): bool => $import->getOptions()->isHubSpot
        ));
    }

    /**
     * @return Import[] files for which nobody clicked Import, and finished ones, from before this day
     */
    public function findOld(\DateTime $before): array
    {
        return $this->createQueryBuilder('im')
            ->where('im.addedAt < :before')
            ->andWhere('im.status <> :running')
            ->setParameter('before', $before)
            ->setParameter('running', Import::STATUS_RUNNING)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return int[]
     */
    public function findRunningIds(): array
    {
        return array_map(intval(...), $this->createQueryBuilder('im')
            ->select('im.id')
            ->where('im.status = :running')
            ->setParameter('running', Import::STATUS_RUNNING)
            ->orderBy('im.id')
            ->getQuery()
            ->getSingleColumnResult());
    }

    public function start(Import $import): void
    {
        $this->_em->createQueryBuilder()
            ->update(Import::class, 'im')
            ->set('im.status', ':running')
            ->where('im.id = :id')
            ->andWhere('im.status = :new')
            ->setParameter('running', Import::STATUS_RUNNING)
            ->setParameter('new', Import::STATUS_NEW)
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
        $this->_em->refresh($import);
    }

    /**
     * Only one browser window or command at a time may save the rows.
     *
     * @return bool false when somebody else is at it
     */
    public function lock(Import $import, int $seconds): bool
    {
        return 1 === $this->_em->createQueryBuilder()
            ->update(Import::class, 'im')
            ->set('im.lockedUntil', ':until')
            ->where('im.id = :id')
            ->andWhere('im.status = :running')
            ->andWhere('im.lockedUntil IS NULL OR im.lockedUntil < :now')
            ->setParameter('until', new \DateTime("+{$seconds} seconds"), 'datetime')
            ->setParameter('now', new \DateTime(), 'datetime')
            ->setParameter('running', Import::STATUS_RUNNING)
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
    }

    public function refresh(Import $import): void
    {
        $this->_em->refresh($import);
    }

    public function unlock(Import $import): void
    {
        $this->_em->createQueryBuilder()
            ->update(Import::class, 'im')
            ->set('im.lockedUntil', 'NULL')
            ->where('im.id = :id')
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Written after every row, so that a broken import goes on where it stopped.
     *
     * @param string $counter created, updated or skipped
     */
    public function moveOn(Import $import, int $row, int $offset, string $counter): void
    {
        $this->_em->createQueryBuilder()
            ->update(Import::class, 'im')
            ->set('im.position', ':row')
            ->set('im.offset', ':offset')
            ->set("im.{$counter}", "im.{$counter} + 1")
            ->where('im.id = :id')
            ->setParameter('row', $row)
            ->setParameter('offset', $offset)
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * After an error of the database Doctrine refuses to save anything more in this request.
     */
    public function canSaveMore(): bool
    {
        return $this->_em->isOpen();
    }

    /**
     * The import as it is now, with nothing remembered from before.
     */
    public function reload(int $id): ?Import
    {
        $this->forgetRecords();

        return $this->find($id);
    }

    /**
     * Doctrine keeps every record it has seen, which fills up the memory in a long import.
     */
    public function forgetRecords(): void
    {
        $this->_em->clear();
    }

    public function finish(Import $import): void
    {
        $this->_em->createQueryBuilder()
            ->update(Import::class, 'im')
            ->set('im.status', ':done')
            ->set('im.finishedAt', ':now')
            ->set('im.lockedUntil', 'NULL')
            ->where('im.id = :id')
            ->setParameter('done', Import::STATUS_DONE)
            ->setParameter('now', new \DateTime(), 'datetime')
            ->setParameter('id', $import->getId())
            ->getQuery()
            ->execute();
    }
}
