<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Campaign;

use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use MauticPlugin\MautomicCrmBundle\Entity\CampaignDealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\EventListener\CampaignStageDecisionSubscriber;

/**
 * Which deal a campaign action is about: the one whose stage led to it, otherwise the contact's newest open deal.
 */
class CampaignDealFinder
{
    private const DEAL_ID = 'crm_deal_id';

    public function __construct(
        private readonly DealRepository $dealRepository,
        private readonly LeadEventLogRepository $logRepository,
        private readonly CampaignDealRepository $campaignDealRepository,
    ) {
    }

    /**
     * Keep the deal with the decision, so the actions after it find it again, also days later.
     */
    public function remember(LeadEventLog $decision, Deal $deal): void
    {
        $decision->appendToMetadata([self::DEAL_ID => $deal->getId()]);
    }

    /**
     * @param LeadEventLog $action     log of the action for one contact
     * @param int|null     $pipelineId where to look for the newest open deal, or null for all pipelines
     */
    public function find(LeadEventLog $action, ?int $pipelineId): ?Deal
    {
        $contactId = (int) $action->getLead()->getId();
        $dealId    = $this->findRememberedId($action);
        if (null !== $dealId) {
            $deal = $this->dealRepository->find($dealId);
        } else {
            $entry = $this->campaignDealRepository->findEntry((int) $action->getCampaign()->getId(), $contactId, (int) $action->getRotation());
            if (null === $entry) {
                return $this->dealRepository->findNewestOpenForContact($contactId, $pipelineId);
            }
            $deal = $entry->getDeal();
        }

        // Never another deal instead, even if this one has been deleted since

        return $deal instanceof Deal && $deal->isPublished() ? $deal : null;
    }

    /**
     * The deal of the nearest decision "Deal stage changed" above the action.
     */
    private function findRememberedId(LeadEventLog $action): ?int
    {
        for ($event = $action->getEvent()->getParent(); null !== $event; $event = $event->getParent()) {
            if (CampaignStageDecisionSubscriber::TYPE !== $event->getType()) {
                continue;
            }

            $log = $this->logRepository->createQueryBuilder('l')
                ->select('l.metadata')
                ->where('l.event = :event')
                ->andWhere('l.lead = :contact')
                ->andWhere('l.rotation = :rotation')
                ->setParameter('event', $event->getId())
                ->setParameter('contact', $action->getLead()->getId())
                ->setParameter('rotation', $action->getRotation())
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if (isset($log['metadata'][self::DEAL_ID])) {
                return (int) $log['metadata'][self::DEAL_ID];
            }
        }

        return null;
    }
}
