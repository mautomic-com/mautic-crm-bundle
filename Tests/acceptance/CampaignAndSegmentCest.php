<?php

declare(strict_types=1);

namespace MautomicCrmTests;

use MautomicCrmTests\Step\Acceptance\MauticStep;
use MautomicCrmTests\Step\Acceptance\PipelineStep;

class CampaignAndSegmentCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    /**
     * The whole path from marketing to sales and back: segment → campaign → deal → segment of contacts with a deal.
     */
    public function campaignCreatesDealThatSegmentsCanFind(AcceptanceTester $I, MauticStep $mautic, PipelineStep $pipelines): void
    {
        $I->wantTo('Create a deal from a campaign and find its contact with a segment filter');

        $pipeline = $I->uniqueName('CampaignPipeline');
        $pipelines->createPipeline($pipeline, '', [
            ['name' => 'Incoming', 'order' => 1, 'probability' => 10],
            ['name' => 'Demo booked', 'order' => 2, 'probability' => 40],
        ]);

        $contact = $I->uniqueName('Contact');
        $email   = strtolower($contact).'@example.com';
        $mautic->createContact($contact, $email);

        $source = $I->uniqueName('Leads');
        $mautic->createSegment($source, 'email', $email);

        $mautic->createDealCampaign(
            $I->uniqueName('Campaign'),
            $source,
            'Demo - {contactfield=firstname}',
            $pipeline,
            'Demo booked'
        );

        // The deal exists, with the contact's name, at the stage chosen in the campaign
        $I->openDeal("Demo - {$contact}");
        $I->waitForText('Demo booked', 15, "//span[contains(@class, 'btn-primary')]");
        $I->takeNamedScreenshot('campaign_deal');

        // Contacts with a deal in that pipeline
        $withDeal = $I->uniqueName('WithDeal');
        $mautic->createSegment($withDeal, 'deal_pipeline', $pipeline, true);
        $mautic->seeOnlyContactInSegment($withDeal, $contact);
        $I->takeNamedScreenshot('segment_with_deal');
    }
}
