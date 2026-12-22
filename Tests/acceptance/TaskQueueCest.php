<?php

declare(strict_types=1);

namespace MautomicCrmTests;

use MautomicCrmTests\Page\Acceptance\TaskQueuePage;
use MautomicCrmTests\Step\Acceptance\TaskStep;

class TaskQueueCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function workThroughQueueInFocusMode(AcceptanceTester $I, TaskStep $tasks): void
    {
        $I->wantTo('Add tasks to a queue and work through them in focus mode');

        $queue = $I->uniqueName('Queue');
        $I->amOnPage(TaskQueuePage::$newURL);
        $I->waitForElementVisible(TaskQueuePage::$nameField, 15);
        $I->hideDebugToolbar();
        $I->fillField(TaskQueuePage::$nameField, $queue);
        $I->clickSaveAndClose('task_queue');
        $I->waitForText($queue, 15, 'h1.page-header-title');
        $queueId = (int) $I->grabFromCurrentUrl('~/view/(\d+)~');

        $done    = $I->uniqueName('QueueDone');
        $skipped = $I->uniqueName('QueueSkip');
        foreach ([$done, $skipped] as $title) {
            $tasks->createTask($title);
            $I->waitForText($title, 15, 'h1.page-header-title');
            $tasks->addTaskToQueue($title, $queue);
        }

        $I->amOnPage(TaskQueuePage::viewURL($queueId));
        $I->waitForText($done, 15);
        $I->see($skipped);

        $I->amOnPage(TaskQueuePage::focusURL($queueId));
        $I->waitForText($done, 15, TaskQueuePage::$focusCard);
        $I->hideDebugToolbar();
        $I->click(TaskQueuePage::$doneButton);
        $I->waitForText($skipped, 15, TaskQueuePage::$focusCard);
        $I->takeNamedScreenshot('queue_focus_second_task');
        $I->hideDebugToolbar();
        $I->click(TaskQueuePage::$skipButton);
        $I->waitForText('All tasks processed!', 15);

        // Saved on the queue and on the task itself
        $I->amOnPage(TaskQueuePage::viewURL($queueId));
        $I->waitForText('Done', 15, TaskQueuePage::itemRow($done));
        $I->see('Completed', TaskQueuePage::itemRow($done));
        $I->see('Skipped', TaskQueuePage::itemRow($skipped));
        $I->takeNamedScreenshot('queue_finished');
    }
}
