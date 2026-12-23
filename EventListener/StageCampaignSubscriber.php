<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\LeadRepository as CampaignContactRepository;
use Mautic\CampaignBundle\Membership\MembershipManager;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\CampaignDeal;
use MauticPlugin\MautomicCrmBundle\Entity\CampaignDealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Event\DealStageEnteredEvent;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds the contacts of a deal to the campaign chosen for the stage that the deal has reached.
 */
class StageCampaignSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly MembershipManager $membershipManager,
        private readonly CampaignContactRepository $campaignContactRepository,
        private readonly CampaignDealRepository $campaignDealRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            MautomicCrmEvents::DEAL_STAGE_ENTERED => ['onDealStageEntered', 0],
        ];
    }

    public function onDealStageEntered(DealStageEnteredEvent $event): void
    {
        $deal     = $event->getDeal();
        $stage    = $event->getStage();
        $campaign = $stage->getCampaign();
        if (null === $campaign || $campaign->isDeleted() || !$campaign->isPublished()) {
            return;
        }

        $contacts = $stage->isAllPeople()
            ? array_map(static fn (DealContact $person): Lead => $person->getContact(), $deal->getPeople())
            : array_filter([$deal->getContact()]);

        foreach ($contacts as $contact) {
            try {
                $this->addToCampaign($contact, $campaign, $deal, $event->isByCampaign());
            } catch (\Exception $e) {
                // The deal is already saved, so whoever moved it must not see an error
                $this->logger->error('CRM: A contact of a deal could not be added to a campaign: '.$e->getMessage(), ['exception' => $e]);
            }
        }
    }

    private function addToCampaign(Lead $contact, Campaign $campaign, Deal $deal, bool $isByCampaign): void
    {
        $membership = $this->campaignContactRepository->findOneBy(['lead' => $contact, 'campaign' => $campaign]);
        if (null !== $membership) {
            // Someone took the contact out of the campaign on purpose
            $wasTakenOut = $membership->wasManuallyRemoved() && null === $membership->getDateLastExited();

            // Campaigns never restart each other, otherwise two of them could go on forever
            if ($wasTakenOut || $isByCampaign || !$campaign->allowRestart()) {
                return;
            }
        }

        // Added as if by hand, otherwise Mautic removes contacts that are not in a segment of the campaign
        $this->membershipManager->addContact($contact, $campaign);

        $contactId  = (int) $contact->getId();
        $campaignId = (int) $campaign->getId();
        $rotation   = $this->campaignContactRepository->getContactRotations([$contactId], $campaignId)[$contactId]['rotation'] ?? null;
        if (null === $rotation) {
            return;
        }

        $entry = $this->campaignDealRepository->findEntry($campaignId, $contactId, (int) $rotation)
            ?? new CampaignDeal($campaign, $contact, (int) $rotation, $deal);
        $this->campaignDealRepository->saveEntity($entry->setDeal($deal));
    }
}
