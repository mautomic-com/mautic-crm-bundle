<?php

declare(strict_types=1);

namespace MautomicCrmTests\Step\Acceptance;

use Facebook\WebDriver\WebDriverKeys;
use MautomicCrmTests\AcceptanceTester;
use MautomicCrmTests\Page\Acceptance\TaskPage;

class TaskStep extends AcceptanceTester
{
    /**
     * Create a task via the new task form.
     */
    public function createTask(string $title, string $description = '', ?string $dealName = null): void
    {
        $I = $this;
        $I->amOnPage(TaskPage::$newURL);
        $I->waitForElementVisible(TaskPage::$titleField, 15);
        $I->hideDebugToolbar();
        $I->fillField(TaskPage::$titleField, $title);

        if ('' !== $description) {
            $I->fillField(TaskPage::$descriptionField, $description);
        }

        if (null !== $dealName) {
            $I->selectChosenOption(TaskPage::$dealField, $dealName);
        }

        $I->clickSaveAndClose('task');
        $I->waitForPageLoad();
    }

    /**
     * Grab a task title from the list at given position (1-indexed).
     */
    public function grabTaskNameFromList(int $position): string
    {
        $I     = $this;
        $xpath = "//*[@id='taskTable']/tbody/tr[{$position}]/td[2]//a";

        return $I->grabTextFrom($xpath);
    }

    /**
     * Click dropdown option on a task list row.
     */
    public function selectListDropdownOption(int $rowPosition, int $optionPosition): void
    {
        $I = $this;
        $I->click("//*[@id='taskTable']/tbody/tr[{$rowPosition}]/td[1]//button");
        $I->waitForElementClickable(
            "//*[@id='taskTable']/tbody/tr[{$rowPosition}]/td[1]//ul/li[{$optionPosition}]/a",
            10
        );
        $I->click("//*[@id='taskTable']/tbody/tr[{$rowPosition}]/td[1]//ul/li[{$optionPosition}]/a");
    }

    /**
     * Tick a task in the list and add it to a queue with the bulk action.
     */
    public function addTaskToQueue(string $title, string $queueName): void
    {
        $I = $this;
        $I->amOnPage(TaskPage::$URL.'?search='.urlencode($title));
        $row = "//*[@id='taskTable']//tr[.//a[normalize-space()='{$title}']]";
        $I->waitForElementVisible($row, 15);
        $I->hideDebugToolbar();
        $I->click("{$row}/td[1]//input[@type='checkbox']");
        $I->waitForElementClickable('.toolbar--batch-actions .dropdown-toggle', 10);
        $I->wait(1); // the toolbar slides in, and the menu opens where it was at the time of the click
        $I->click('.toolbar--batch-actions .dropdown-toggle');
        $I->waitForElementClickable("//*[contains(@class, 'toolbar--batch-actions')]//a[contains(., '{$queueName}')]", 10);
        // With the keyboard: Mautic's "1 item selected" label can cover the last menu item
        $I->pressKey("//*[contains(@class, 'toolbar--batch-actions')]//a[contains(., '{$queueName}')]", WebDriverKeys::ENTER);
        $I->waitForText("Add selected tasks to queue \"{$queueName}\"?", 10, '.confirmation-modal');
        $I->waitForElementVisible('.confirmation-modal .btn-danger', 10);
        $I->click('.confirmation-modal .btn-danger');
        $I->waitForText('added to queue', 15);
    }
}
