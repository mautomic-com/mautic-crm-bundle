<?php

declare(strict_types=1);

namespace MautomicCrmTests\Step\Acceptance;

use MautomicCrmTests\AcceptanceTester;

/**
 * Steps on Mautic's own screens (contacts, segments, campaigns) that the CRM flows start from.
 */
class MauticStep extends AcceptanceTester
{
    public function createContact(string $firstName, string $email): void
    {
        $I = $this;
        $I->amOnPage('/s/contacts/new');
        $I->waitForElementVisible('#lead_firstname', 15);
        $I->hideDebugToolbar();
        $I->fillField('#lead_firstname', $firstName);
        $I->fillField('#lead_email', $email);
        $I->clickSaveAndClose('lead');
        $I->waitForElementNotVisible('#lead_firstname', 15);
        $I->waitForText($firstName, 15);
    }

    /**
     * Create a segment with one filter, then build it. A select filter takes the option's label as its value.
     */
    public function createSegment(string $name, string $filterField, string $value, bool $isSelect = false): void
    {
        $I = $this;
        $I->amOnPage('/s/segments/new');
        $I->waitForElementVisible('#leadlist_name', 15);
        $I->hideDebugToolbar();
        $I->fillField('#leadlist_name', $name);
        $I->click('a[href="#filters"]');
        $I->waitForElementVisible('#available_segment_filters_chosen', 10);
        $I->selectChosenOption('#available_segment_filters', $filterField);

        $element = $isSelect ? 'select' : 'input';
        $filter  = "#leadlist_filters {$element}[id$='_properties_filter']";
        $I->waitForElement($filter, 15);
        if ($isSelect) {
            $I->selectChosenOption($filter, $value);
        } else {
            $I->fillField($filter, $value);
        }

        $I->clickSaveAndClose('leadlist');
        $I->waitForElementNotVisible('#leadlist_name', 15);
        $I->runMauticCommand('mautic:segments:update');
    }

    /**
     * Create a campaign that takes a segment's contacts straight to "Create deal", then run it.
     */
    public function createDealCampaign(string $name, string $segment, string $dealName, string $pipeline, string $stage): void
    {
        $I = $this;
        $I->amOnPage('/s/campaigns/new');
        $I->waitForElementVisible('#campaign_name', 15);
        $I->hideDebugToolbar();
        $I->fillField('#campaign_name', $name);
        $I->executeJS("document.querySelector('#campaign_isPublished_1').checked = true;");

        // Contact source: the segment
        $I->executeJS('Mautic.launchCampaignEditor();');
        $I->waitForElementVisible('#SourceList_chosen', 15);
        $I->selectChosenOption('#SourceList', 'lists');
        $I->waitForElement('#campaign_leadsource_lists', 15);
        $I->waitForElementVisible('#CampaignEventModal', 15);
        // Mautic lists segments as "Name (id)"
        $segmentId = $I->grabAttributeFrom("//select[@id='campaign_leadsource_lists']/option[starts-with(normalize-space(), '{$segment} (')]", 'value');
        $I->selectChosenOption('#campaign_leadsource_lists', $segmentId);
        $I->click('#CampaignEventModal .modal-form-buttons .btn-save');
        $I->waitForElementVisible('#CampaignEvent_lists', 15);
        $I->waitForElementNotVisible('#CampaignEventModal', 15);

        // Action: Create deal
        $I->click('.jtk-endpoint.jtk-endpoint-anchor-leadsource.CampaignEvent_lists');
        $I->waitForElementVisible('#ActionGroupSelector', 10);
        $I->click('#ActionGroupSelector .tile');
        $I->waitForElementVisible('#ActionList_chosen', 10);
        $I->selectChosenOption('#ActionList', 'deal.create');
        $I->waitForElementVisible('#campaignevent_properties_name', 15);
        $I->fillField('#campaignevent_properties_name', $dealName);
        $I->selectChosenOption('#campaignevent_properties_pipeline', $pipeline);
        $I->selectChosenOption('#campaignevent_properties_stage', "{$pipeline} > {$stage}");
        $I->takeNamedScreenshot('campaign_create_deal_form');
        $I->click('#CampaignEventModal .modal-form-buttons .btn-save');
        $I->waitForElementNotVisible('#CampaignEventModal', 15);
        $I->waitForText('Create deal', 15, '#CampaignCanvas');
        $I->takeNamedScreenshot('campaign_builder');

        $I->executeJS('Mautic.closeCampaignBuilder();');
        $I->waitForElementNotVisible('#campaign-builder', 15);
        $I->clickSaveAndClose('campaign');
        $I->waitForElementNotVisible('#campaign_name', 15);

        $I->runMauticCommand('mautic:campaigns:rebuild');
        $I->runMauticCommand('mautic:campaigns:trigger');
    }

    public function seeOnlyContactInSegment(string $segment, string $contactFirstName): void
    {
        $I = $this;
        // Mautic makes the alias from the name's letters and digits
        $alias = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $segment));
        $I->amOnPage('/s/contacts?search='.urlencode("segment:{$alias}"));
        $I->waitForText($contactFirstName, 15, '#leadTable');
        $I->seeNumberOfElements('#leadTable tbody tr', 1);
    }
}
