<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\LeadBundle\Event\LeadEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Notes that are only about a deleted contact go with it: no page would show them, so nobody could find or delete them.
 */
class ContactDeleteSubscriber implements EventSubscriberInterface
{
    /** @var array<int, int[]> notes by the contact that is being deleted */
    private array $notes = [];

    public function __construct(
        private readonly NoteRepository $noteRepository,
    ) {
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LeadEvents::LEAD_PRE_DELETE  => ['onContactPreDelete', 0],
            LeadEvents::LEAD_POST_DELETE => ['onContactPostDelete', 0],
        ];
    }

    public function onContactPreDelete(LeadEvent $event): void
    {
        $id               = (int) $event->getLead()->getId();
        $this->notes[$id] = $this->noteRepository->findOnlyOnContact($id);
    }

    public function onContactPostDelete(LeadEvent $event): void
    {
        $contact = $event->getLead();
        $id      = (int) ($contact->deletedId ?? $contact->getId());
        $this->noteRepository->deleteByIds($this->notes[$id] ?? []);
        unset($this->notes[$id]);
    }
}
