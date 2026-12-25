<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;

/**
 * Finds the contact and the deal of a conversation.
 */
class ThreadLinker
{
    public function __construct(
        private readonly LeadRepository $contacts,
        private readonly DealRepository $deals,
    ) {
    }

    /**
     * Fills in what is missing, and never changes what somebody chose.
     *
     * @param string $otherEmail of the same person, when they want answers somewhere else
     */
    public function link(MailThread $thread, string $otherEmail = ''): void
    {
        if (null === $thread->getContact()) {
            $thread->setContact($this->findContact($thread->getPersonEmail()) ?? $this->findContact($otherEmail));
        }

        $contact = $thread->getContact();
        if (null === $contact || null !== $thread->getDeal()) {
            return;
        }

        // With more than one open deal only a person knows which one it is about
        if (1 === $this->deals->countOpenDealsForContact((int) $contact->getId())) {
            $thread->setDeal($this->deals->findNewestOpenForContact((int) $contact->getId()));
        }
    }

    /**
     * Mautic allows several contacts with the same address. The oldest one is taken.
     */
    public function findContact(string $email): ?Lead
    {
        if ('' === $email) {
            return null;
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->contacts->getLeadByEmail($email, true) ?? []);

        return [] === $ids ? null : $this->contacts->find(min($ids));
    }
}
