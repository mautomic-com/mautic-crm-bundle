<?php

declare(strict_types=1);

namespace MautomicCrmTests;

use Facebook\WebDriver\WebDriverKeys;
use MautomicCrmTests\Page\Acceptance\DealPage;
use MautomicCrmTests\Step\Acceptance\DealStep;

class DealManagementCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function createDeal(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Create a new deal');

        $name = $I->uniqueName('Deal');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified', '10000');

        $I->waitForText($name, 15);
        $I->takeNamedScreenshot('deal_created');
    }

    public function viewDealDetail(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('View deal detail page with tasks and notes sections');

        $name = $I->uniqueName('DealView');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified');

        $I->waitForText($name, 15);

        // Verify deal detail sections exist
        $I->waitForText('Open tasks', 15);
        $I->waitForText('Timeline', 15);
        $I->takeNamedScreenshot('deal_detail_view');
    }

    public function editDeal(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Edit an existing deal');

        $name = $I->uniqueName('DealEdit');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified');

        // Now on detail view, click edit
        $I->waitForText($name, 15);
        $I->click(DealPage::$editButton);
        $I->waitForElementVisible(DealPage::$nameField, 15);
        $I->hideDebugToolbar();

        $editedName = $name.' Edited';
        $I->fillField(DealPage::$nameField, $editedName);
        $I->clickSaveAndClose('deal');
        $I->waitForPageLoad();

        $I->waitForText($editedName, 15);
        $I->takeNamedScreenshot('deal_edited');
    }

    public function quickStageChange(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Change deal stage via quick stage buttons');

        $name = $I->uniqueName('DealStage');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified');

        $I->waitForText($name, 15);
        $I->takeNamedScreenshot('deal_before_stage_change');

        // Click the "Meeting" stage button via XPath (form submit button containing text)
        $I->click("//form[contains(@action, '/stage')]//button[contains(., 'Meeting')]");
        $I->waitForText('Deal stage updated successfully.', 15);
        $I->see('Meeting', '#deal-stages [aria-current="step"]');

        // The move is on the timeline, which can be narrowed to one type
        $I->waitForPageLoad();
        $I->see('Moved to Meeting', '#deal-timeline');
        $I->click('Notes', '#deal-timeline');
        $I->dontSee('Moved to Meeting', '#deal-timeline');
        $I->click('Stages', '#deal-timeline');
        $I->see('Moved to Meeting', '#deal-timeline');
        $I->dontSee('Deal created', '#deal-timeline');

        $I->takeNamedScreenshot('deal_after_stage_change');
    }

    public function deleteDeal(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Delete a deal');

        $name = $I->uniqueName('DealDel');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified');

        $I->waitForText($name, 15);

        // Click options dropdown and delete
        $I->waitForElementClickable(DealPage::$dropDown, 10);
        $I->click(DealPage::$dropDown);
        $I->waitForElementClickable(DealPage::$deleteAction, 5);
        $I->click(DealPage::$deleteAction);
        $I->confirmDeletion();
        $I->waitForPageLoad();

        $I->waitForText('deleted', 15);
        $I->takeNamedScreenshot('deal_deleted');
    }

    public function createDealWithCustomFieldValues(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Create a deal and verify custom fields appear on form');

        $name = $I->uniqueName('DealCF');

        $I->amOnPage(DealPage::$newURL);
        $I->waitForElementVisible(DealPage::$nameField, 15);
        $I->hideDebugToolbar();

        // Verify the standard form fields are present (Chosen containers, not hidden native selects)
        $I->seeElement(DealPage::$nameField);
        $I->seeElement('#deal_pipeline_chosen');
        $I->seeElement('#deal_stage_chosen');

        // Fill form and save
        $I->fillField(DealPage::$nameField, $name);
        $I->selectChosenOption(DealPage::$pipelineField, 'E2E Default Pipeline');
        $I->wait(2);
        $I->selectChosenOption(DealPage::$stageField, 'Proposal');
        $I->clickSaveAndClose('deal');
        $I->waitForPageLoad();

        $I->waitForText($name, 15);
        $I->takeNamedScreenshot('deal_custom_fields_form');
    }

    public function saveView(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Filter the deal list, save the filters as a view, and delete the view');

        $small = $I->uniqueName('SmallListed');
        $big   = $I->uniqueName('BigListed');
        foreach ([$small => '100', $big => '7654321'] as $name => $amount) {
            $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified', (string) $amount);
            $I->waitForText($name, 15, 'h1.page-header-title');
        }

        $I->amOnPage('/s/mautomic/deals?search='); // Mautic remembers the last search, here from an earlier test
        $I->waitForElement('#deal-filter-toggle', 15);
        $I->hideDebugToolbar();
        $I->dontSeeElement('#deal-view-toggle');
        $I->click('#deal-filter-toggle');
        $I->waitForElementVisible('#deal-filter-min', 10);
        $I->fillField('#deal-filter-min', '7000000');
        $I->click('Show deals', '#deal-filter-form');
        $I->waitForElement('#deal-view-toggle', 15);
        $I->waitForPageLoad();
        $I->see($big, '#dealTable');
        $I->dontSee($small, '#dealTable');

        $view = $I->uniqueName('View');
        $I->hideDebugToolbar();
        $I->click('#deal-view-toggle');
        $I->waitForElementVisible('#deal_view_name', 10);
        $I->fillField('#deal_view_name', $view);
        $I->pressKey('#deal_view_name', WebDriverKeys::ENTER);
        $I->waitForElement('#deal-view-delete', 15);
        $I->see($view, '#deal-views li.active');
        $I->takeNamedScreenshot('deal_view_saved');

        $I->click('All deals', '#deal-views');
        $I->waitForElementNotVisible('#deal-view-toggle', 15);
        $I->click($view, '#deal-views');
        $I->waitForElement('#deal-view-delete', 15);
        $I->waitForPageLoad();
        $I->see($big, '#dealTable');
        $I->dontSee($small, '#dealTable');

        $I->hideDebugToolbar();
        $I->click('#deal-view-delete');
        $I->waitForElementVisible('.confirmation-modal .btn-danger', 10);
        $I->click('.confirmation-modal .btn-danger');
        $I->waitForElementNotVisible('#deal-view-delete', 15);
        $I->dontSee($view, '#deal-views');
    }
}
