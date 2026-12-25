<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThreadRepository;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds the CRM tab (deals, open tasks, latest notes) to Mautic's contact page.
 */
final class ContactTabSubscriber implements EventSubscriberInterface
{
    public const LATEST_NOTES = 5;

    private const LATEST_THREADS = 10;

    private const CONTACT_PAGE = '@MauticLead/Lead/lead.html.twig';

    public function __construct(
        private readonly RecordVisibility $visibility,
        private readonly DealRepository $dealRepository,
        private readonly TaskRepository $taskRepository,
        private readonly NoteRepository $noteRepository,
        private readonly MailThreadRepository $threads,
        private readonly CorePermissions $security,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => ['onContactPage', 0],
        ];
    }

    public function onContactPage(CustomContentEvent $event): void
    {
        $isTab     = $event->checkContext(self::CONTACT_PAGE, 'tabs');
        $isContent = $event->checkContext(self::CONTACT_PAGE, 'tabs.content');
        $contact   = $event->getVars()['lead'] ?? null;

        if ((!$isTab && !$isContent) || !$contact instanceof Lead || !$this->visibility->canView('deals')) {
            return;
        }

        $contactId = (int) $contact->getId();

        if ($isTab) {
            $event->addTemplate('@MautomicCrm/Contact/tab.html.twig', [
                'crmOpenDeals' => $this->dealRepository->countOpenDealsForContact($contactId, $this->visibility->onlyOf('deals')),
            ]);

            return;
        }

        $canViewTasks = $this->visibility->canView('tasks');
        $canViewNotes = $this->visibility->canView('notes');

        $event->addTemplate('@MautomicCrm/Contact/tab_content.html.twig', [
            'crm' => [
                'contactId'     => $contactId,
                'deals'         => $this->dealRepository->findForContactPage($contactId, $this->visibility->onlyOf('deals')),
                'tasks'         => $canViewTasks ? $this->taskRepository->findOpenTasksForContact($contactId, $this->visibility->onlyOf('tasks')) : [],
                'notes'         => $canViewNotes ? $this->noteRepository->findLatestForContact($contactId, $this->visibility->onlyOf('notes'), self::LATEST_NOTES) : [],
                'threads'       => $this->security->isGranted('mautomic_crm:inbox:enable') ? $this->threads->findByContact($contactId, self::LATEST_THREADS) : [],
                'canViewTasks'  => $canViewTasks,
                'canViewNotes'  => $canViewNotes,
                'canCreateDeal' => $this->visibility->canCreate('deals'),
                'canCreateTask' => $this->visibility->canCreate('tasks'),
                'canCreateNote' => $this->visibility->canCreate('notes'),
            ],
        ]);
    }
}
