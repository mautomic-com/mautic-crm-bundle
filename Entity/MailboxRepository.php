<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Mailbox>
 */
class MailboxRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'mb';
    }

    /**
     * @return array<int, array<int, string>>
     */
    protected function getDefaultOrder(): array
    {
        return [[$this->getTableAlias().'.name', 'ASC']];
    }

    /**
     * @return Mailbox[]
     */
    public function findPublished(): array
    {
        return $this->findBy(['isPublished' => true], ['name' => 'ASC']);
    }

    /**
     * Only one browser window or command at a time may read a mailbox.
     *
     * @return bool false when somebody else is at it
     */
    public function lock(Mailbox $mailbox, int $seconds): bool
    {
        return 1 === $this->_em->createQueryBuilder()
            ->update(Mailbox::class, 'mb')
            ->set('mb.lockedUntil', ':until')
            ->where('mb.id = :id')
            ->andWhere('mb.lockedUntil IS NULL OR mb.lockedUntil < :now')
            ->setParameter('until', new \DateTime("+{$seconds} seconds"), 'datetime')
            ->setParameter('now', new \DateTime(), 'datetime')
            ->setParameter('id', $mailbox->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Without Doctrine, which saves nothing more after an error of the database.
     */
    public function skip(Mailbox $mailbox, string $folder, int $validity, int $uid): void
    {
        $mailbox->setPosition($folder, $validity, $uid);
        $this->_em->getConnection()->update(
            $this->getTableName(),
            ['folders' => $mailbox->getPositions(), 'locked_until' => null],
            ['id' => $mailbox->getId()],
            ['folders' => 'json']
        );
    }

    /**
     * After an error of the database Doctrine refuses to save anything more in this request.
     */
    public function canSaveMore(): bool
    {
        return $this->_em->isOpen();
    }

    public function refresh(Mailbox $mailbox): void
    {
        $this->_em->refresh($mailbox);
    }

    public function unlock(Mailbox $mailbox): void
    {
        $this->_em->createQueryBuilder()
            ->update(Mailbox::class, 'mb')
            ->set('mb.lockedUntil', 'NULL')
            ->where('mb.id = :id')
            ->setParameter('id', $mailbox->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * Right away and alone, because the old token may not work any more. When somebody has signed in anew in the meantime,
     * their token stays.
     */
    public function replaceToken(Mailbox $mailbox, string $token): void
    {
        $unitOfWork = $this->_em->getUnitOfWork();
        $before     = $mailbox->getToken();
        $isSaved    = $before === ($unitOfWork->getOriginalEntityData($mailbox)['token'] ?? null);
        $mailbox->setToken($token);
        if (!$isSaved) {
            return;
        }

        $this->_em->createQueryBuilder()
            ->update(Mailbox::class, 'mb')
            ->set('mb.token', ':token')
            ->where('mb.id = :id')
            ->andWhere('mb.token = :before')
            ->setParameter('token', $token)
            ->setParameter('before', $before)
            ->setParameter('id', $mailbox->getId())
            ->getQuery()
            ->execute();
        $unitOfWork->setOriginalEntityProperty(spl_object_id($mailbox), 'token', $token);
    }
}
