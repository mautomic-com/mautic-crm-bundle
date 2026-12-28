<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Event\CompanyMergeEvent;
use Mautic\LeadBundle\Event\LeadMergeEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealContactRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * When Mautic merges two contacts or companies, the CRM records of the one that disappears move to the one that stays.
 * Mautic deletes it right after these events, and without this its deals would lose their contact or company.
 */
class MergeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private DealContactRepository $people,
    ) {
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LeadEvents::LEAD_POST_MERGE    => ['onContactMerge', 0],
            LeadEvents::COMPANY_POST_MERGE => ['onCompanyMerge', 0],
        ];
    }

    public function onContactMerge(LeadMergeEvent $event): void
    {
        $this->mergePeople($event->getVictor(), $event->getLoser());

        foreach ([Deal::class, Task::class, Note::class, MailThread::class] as $entity) {
            $this->move($entity, 'contact', (int) $event->getLoser()->getId(), (int) $event->getVictor()->getId());
        }
    }

    public function onCompanyMerge(CompanyMergeEvent $event): void
    {
        $this->move(Deal::class, 'company', (int) $event->getLoser()->getId(), (int) $event->getVictor()->getId());
    }

    /**
     * A person can be on a deal only once. With both contacts on it, the one that stays takes over a missing role.
     */
    private function mergePeople(Lead $victor, Lead $loser): void
    {
        $kept = [];
        foreach ($this->people->findBy(['contact' => $victor]) as $person) {
            $kept[(int) $person->getDeal()->getId()] = $person;
        }

        foreach ($this->people->findBy(['contact' => $loser]) as $person) {
            $same = $kept[(int) $person->getDeal()->getId()] ?? null;
            if (null === $same) {
                $this->update(DealContact::class, 'contact', (int) $victor->getId(), 'id', (int) $person->getId());
            } elseif (null === $same->getRole() && null !== $person->getRole()) {
                $same->setRole($person->getRole());
                $this->em->persist($same);
                $this->em->flush();
            }
        }
    }

    /**
     * @param class-string $entity
     */
    private function move(string $entity, string $field, int $from, int $to): void
    {
        $this->update($entity, $field, $to, $field, $from);
    }

    /**
     * @param class-string $entity
     */
    private function update(string $entity, string $field, int $value, string $whereField, int $where): void
    {
        $this->em->createQueryBuilder()
            ->update($entity, 'e')
            ->set('e.'.$field, ':value')
            ->where("e.{$whereField} = :where")
            ->setParameter('value', $value)
            ->setParameter('where', $where)
            ->getQuery()
            ->execute();
    }
}
