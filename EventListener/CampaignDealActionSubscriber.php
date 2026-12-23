<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Campaign\CampaignDealFinder;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Form\Type\CreateTaskActionType;
use MauticPlugin\MautomicCrmBundle\Form\Type\MoveDealActionType;
use MauticPlugin\MautomicCrmBundle\Helper\ContactTokens;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The campaign actions "Create task" and "Move deal".
 */
class CampaignDealActionSubscriber implements EventSubscriberInterface
{
    public const CREATE_TASK = 'deal.create_task';

    public const MOVE_DEAL = 'deal.move';

    public function __construct(
        private readonly CampaignDealFinder $dealFinder,
        private readonly StageRepository $stageRepository,
        private readonly UserRepository $userRepository,
        private readonly DealModel $dealModel,
        private readonly TaskModel $taskModel,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD                 => ['onCampaignBuild', 0],
            MautomicCrmEvents::ON_CAMPAIGN_CREATE_TASK_ACTION => ['onCreateTask', 0],
            MautomicCrmEvents::ON_CAMPAIGN_MOVE_DEAL_ACTION   => ['onMoveDeal', 0],
        ];
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addAction(self::CREATE_TASK, [
            'label'          => 'mautomic_crm.campaign.event.create_task',
            'description'    => 'mautomic_crm.campaign.event.create_task_descr',
            'batchEventName' => MautomicCrmEvents::ON_CAMPAIGN_CREATE_TASK_ACTION,
            'formType'       => CreateTaskActionType::class,
        ]);

        $event->addAction(self::MOVE_DEAL, [
            'label'          => 'mautomic_crm.campaign.event.move_deal',
            'description'    => 'mautomic_crm.campaign.event.move_deal_descr',
            'batchEventName' => MautomicCrmEvents::ON_CAMPAIGN_MOVE_DEAL_ACTION,
            'formType'       => MoveDealActionType::class,
        ]);
    }

    public function onCreateTask(PendingEvent $event): void
    {
        if (!$event->checkContext(self::CREATE_TASK)) {
            return;
        }

        $config     = $event->getEvent()->getProperties();
        $pipelineId = (int) ($config['pipeline'] ?? 0) ?: null;
        $assigneeId = (int) ($config['owner'] ?? 0);
        $assignee   = 0 === $assigneeId ? null : $this->userRepository->find($assigneeId);

        foreach ($event->getContacts() as $logId => $contact) {
            $log = $event->getPending()->get($logId);

            // Without a deal there is still someone to call, so the task is only about the contact
            $deal  = $this->dealFinder->find($log, $pipelineId);
            $owner = $assignee ?? $deal?->getOwner() ?? $contact->getOwner();

            $task = new Task();
            $task->setTitle($this->getTitle((string) ($config['title'] ?? ''), $contact));
            $task->setPriority((string) ($config['priority'] ?? 'normal'));
            $task->setDueDate($this->getDueDate((int) ($config['due_days'] ?? 0), $owner));
            $task->setDeal($deal);
            $task->setContact($contact);
            $task->setOwner($owner);
            $this->taskModel->saveEntity($task);

            $event->pass($log);
        }
    }

    public function onMoveDeal(PendingEvent $event): void
    {
        if (!$event->checkContext(self::MOVE_DEAL)) {
            return;
        }

        $stage    = $this->stageRepository->find((int) ($event->getEvent()->getProperties()['to_stage'] ?? 0));
        $pipeline = $stage?->getPipeline();
        if (!$stage instanceof Stage || null === $pipeline) {
            $event->failAll($this->translator->trans('mautomic_crm.campaign.log.no_stage'));

            return;
        }

        $campaign = (string) $event->getEvent()->getCampaign()->getName();
        foreach ($event->getPending() as $log) {
            $deal   = $this->dealFinder->find($log, (int) $pipeline->getId());
            $isOpen = 'open' === $deal?->getStage()?->getType() && $deal->getPipeline()?->getId() === $pipeline->getId();

            // The campaign goes on in both cases, its log says why the deal stayed where it was
            if (null === $deal || !$isOpen) {
                $event->passWithError($log, $this->translator->trans('mautomic_crm.campaign.log.no_open_deal', ['%pipeline%' => $pipeline->getName()]));
            } elseif (!$this->dealModel->moveByCampaign($deal, $stage, $campaign)) {
                $event->passWithError($log, $this->translator->trans('mautomic_crm.campaign.log.loop', [
                    '%deal%' => $deal->getName(),
                    '%from%' => $deal->getStage()?->getName(),
                    '%to%'   => $stage->getName(),
                ]));
            } else {
                $event->pass($log);
            }
        }
    }

    private function getTitle(string $template, Lead $contact): string
    {
        $title = trim(ContactTokens::replace($template, $contact));

        return mb_substr('' === $title ? $this->translator->trans('mautomic_crm.campaign.event.create_task') : $title, 0, 191);
    }

    /**
     * The end of the day for the person who gets the task, so a task for today isn't overdue at once.
     */
    private function getDueDate(int $days, ?User $owner): \DateTime
    {
        $timezone = $owner?->getTimezone() ?: $this->coreParametersHelper->get('default_timezone') ?: date_default_timezone_get();

        return (new \DateTime('now', new \DateTimeZone($timezone)))->modify('+'.max(0, $days).' days')->setTime(23, 59);
    }
}
