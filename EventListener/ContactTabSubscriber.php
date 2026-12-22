<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\NoteRepository;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds the CRM tab (deals, open tasks, latest notes) to Mautic's contact page.
 */
final class ContactTabSubscriber implements EventSubscriberInterface
{
    public const LATEST_NOTES = 5;

    private const CONTACT_PAGE = '@MauticLead/Lead/lead.html.twig';

    public function __construct(
        private readonly CorePermissions $security,
        private readonly UserHelper $userHelper,
        private readonly DealRepository $dealRepository,
        private readonly TaskRepository $taskRepository,
        private readonly NoteRepository $noteRepository,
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

        if ((!$isTab && !$isContent) || !$contact instanceof Lead || !$this->canView('deals')) {
            return;
        }

        $contactId = (int) $contact->getId();

        if ($isTab) {
            $event->addTemplate('@MautomicCrm/Contact/tab.html.twig', [
                'crmOpenDeals' => $this->dealRepository->countOpenDealsForContact($contactId, $this->onlyCreatedBy('deals')),
            ]);

            return;
        }

        $canViewTasks = $this->canView('tasks');
        $canViewNotes = $this->canView('notes');

        $event->addTemplate('@MautomicCrm/Contact/tab_content.html.twig', [
            'crm' => [
                'contactId'     => $contactId,
                'deals'         => $this->dealRepository->findForContactPage($contactId, $this->onlyCreatedBy('deals')),
                'tasks'         => $canViewTasks ? $this->taskRepository->findOpenTasksForContact($contactId, $this->onlyCreatedBy('tasks')) : [],
                'notes'         => $canViewNotes ? $this->noteRepository->findLatestForContact($contactId, $this->onlyCreatedBy('notes'), self::LATEST_NOTES) : [],
                'canViewTasks'  => $canViewTasks,
                'canViewNotes'  => $canViewNotes,
                'canCreateDeal' => $this->security->isGranted('mautomic_crm:deals:create'),
                'canCreateTask' => $this->security->isGranted('mautomic_crm:tasks:create'),
                'canCreateNote' => $this->security->isGranted('mautomic_crm:notes:create'),
            ],
        ]);
    }

    private function canView(string $group): bool
    {
        return (bool) $this->security->isGranted(
            ["mautomic_crm:{$group}:viewown", "mautomic_crm:{$group}:viewother"],
            'MATCH_ONE'
        );
    }

    /**
     * The same rule as on the CRM lists: without "view other" a user sees only the records they created.
     */
    private function onlyCreatedBy(string $group): ?int
    {
        return $this->security->isGranted("mautomic_crm:{$group}:viewother") ? null : (int) $this->userHelper->getUser()?->getId();
    }
}
