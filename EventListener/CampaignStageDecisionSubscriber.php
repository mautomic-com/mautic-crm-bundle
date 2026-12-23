<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\DecisionEvent;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Campaign\CampaignDealFinder;
use MauticPlugin\MautomicCrmBundle\Campaign\DealContactTracker;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Event\DealStageChangedEvent;
use MauticPlugin\MautomicCrmBundle\Form\Type\DealStageChangedDecisionType;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The campaign decision "Deal stage changed".
 */
class CampaignStageDecisionSubscriber implements EventSubscriberInterface
{
    public const TYPE = 'deal.stage_changed';

    /** @var DealStageChange[] */
    private array $queue = [];

    private bool $isRunning = false;

    public function __construct(
        #[Autowire(service: 'mautomic_crm.campaign.real_time_executioner')]
        private readonly RealTimeExecutioner $executioner,
        private readonly DealContactTracker $contactTracker,
        private readonly CampaignDealFinder $dealFinder,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD                       => ['onCampaignBuild', 0],
            MautomicCrmEvents::DEAL_STAGE_CHANGED                   => ['onDealStageChanged', 0],
            MautomicCrmEvents::ON_CAMPAIGN_DEAL_STAGE_CHANGED       => ['onDecision', 0],
        ];
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addDecision(self::TYPE, [
            'label'       => 'mautomic_crm.campaign.event.deal_stage_changed',
            'description' => 'mautomic_crm.campaign.event.deal_stage_changed_descr',
            'eventName'   => MautomicCrmEvents::ON_CAMPAIGN_DEAL_STAGE_CHANGED,
            'formType'    => DealStageChangedDecisionType::class,
        ]);
    }

    /**
     * Tell the campaigns of everyone on the deal. onDecision() then says which of them the change is for.
     */
    public function onDealStageChanged(DealStageChangedEvent $event): void
    {
        $this->queue[] = $event->getChange();

        // A campaign can move a deal too. Mautic handles one contact at a time, so that change waits for its turn.
        if ($this->isRunning) {
            return;
        }

        $this->isRunning = true;
        try {
            while (null !== $change = array_shift($this->queue)) {
                foreach ($change->getDeal()->getPeople() as $person) {
                    $this->runCampaigns($change, $person->getContact());
                }
            }
        } finally {
            $this->contactTracker->setSystemContact(null);
            $this->isRunning = false;
        }
    }

    private function runCampaigns(DealStageChange $change, Lead $contact): void
    {
        $this->contactTracker->setSystemContact($contact);

        try {
            $this->executioner->execute(self::TYPE, $change);
        } catch (\Exception $e) {
            // The deal is already saved, so whoever moved it must not see an error
            $this->logger->error('CRM: A campaign failed after a deal changed its stage: '.$e->getMessage(), ['exception' => $e]);
        }
    }

    public function onDecision(DecisionEvent $event): void
    {
        $change = $event->getPassthrough();
        if (!$change instanceof DealStageChange || !$event->checkContext(self::TYPE)) {
            return;
        }

        $config    = $event->getLog()->getEvent()->getProperties();
        $toStage   = (int) ($config['to_stage'] ?? 0);
        $fromStage = (int) ($config['from_stage'] ?? 0);
        $isPrimary = $change->getDeal()->getContact()?->getId() === $event->getLog()->getLead()->getId();

        if ($toStage === $change->getToStage()?->getId()
            && \in_array($fromStage, [0, $change->getFromStage()?->getId()], true)
            && ($isPrimary || !empty($config['all_people']))
        ) {
            $this->dealFinder->remember($event->getLog(), $change->getDeal());
            $event->setAsApplicable();
        }
    }
}
