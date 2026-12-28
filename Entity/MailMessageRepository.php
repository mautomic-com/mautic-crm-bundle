<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<MailMessage>
 */
class MailMessageRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'mm';
    }

    public function findByMessageId(Mailbox $mailbox, string $messageId): ?MailMessage
    {
        return $this->findOneBy(['mailbox' => $mailbox, 'hash' => MailMessage::hash($messageId)]);
    }

    /**
     * The conversation of the first of these messages that is here, or one that started from the same message.
     *
     * @param string[] $messageIds
     */
    public function findThread(Mailbox $mailbox, array $messageIds, string $rootId): ?MailThread
    {
        // The list grows with every answer, and the closest ones come first
        foreach (array_slice($messageIds, 0, 30) as $messageId) {
            $message = $this->findByMessageId($mailbox, $messageId);
            if (null !== $message) {
                return $message->getThread();
            }
        }

        return $this->findOneBy(['mailbox' => $mailbox, 'rootHash' => MailMessage::hash($rootId)])?->getThread();
    }

    /**
     * Another conversation that starts with an answer to this message.
     */
    public function findThreadOfAnswers(MailMessage $message): ?MailThread
    {
        foreach ($this->findBy(['mailbox' => $message->getMailbox(), 'rootHash' => $message->getHash()]) as $answer) {
            if ($answer->getThread() !== $message->getThread()) {
                return $answer->getThread();
            }
        }

        return null;
    }

    /**
     * @return MailMessage[] the oldest first
     */
    public function findByThread(MailThread $thread): array
    {
        return $this->findBy(['thread' => $thread], ['sentAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return MailMessage[] messages of the conversations linked to a deal, the newest first
     */
    public function findByDeal(int $dealId, int $limit = 200): array
    {
        return $this->createQueryBuilder('mm')
            ->addSelect('mt')
            ->innerJoin('mm.thread', 'mt')
            ->where('mt.deal = :deal')
            ->setParameter('deal', $dealId)
            ->orderBy('mm.sentAt', 'DESC')
            ->addOrderBy('mm.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
