<?php

declare(strict_types=1);

namespace MautomicCrmTests;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use MautomicCrmTests\Page\Acceptance\PipelinePage;
use MautomicCrmTests\Step\Acceptance\DealStep;
use MautomicCrmTests\Step\Acceptance\PipelineStep;

class PipelineBoardCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function dragDealToAnotherStage(AcceptanceTester $I, PipelineStep $pipelines, DealStep $deals): void
    {
        $I->wantTo('Drag a deal to another stage on the pipeline board');

        // Unique stage names: the deal form lists the stages of every pipeline
        $pipeline = $I->uniqueName('BoardPipeline');
        $from     = $I->uniqueName('From');
        $to       = $I->uniqueName('To');
        $pipelines->createPipeline($pipeline, '', [
            ['name' => $from, 'order' => 1, 'probability' => 10],
            ['name' => $to, 'order' => 2, 'probability' => 50],
        ]);
        $I->waitForElement('#pipeline-board', 15);
        $pipelineId = $I->grabFromCurrentUrl('~/view/(\d+)~');

        $deal = $I->uniqueName('BoardDeal');
        $deals->createDeal($deal, $pipeline, $from, '1200');
        $I->waitForText($deal, 15, 'h1.page-header-title');

        $I->amOnPage(PipelinePage::viewURL((int) $pipelineId));
        $I->waitForText($deal, 15, $this->column($from));
        $I->hideDebugToolbar();

        // The empty column is as tall as the one with the deal, and takes deals down to its bottom
        [$heights, $gaps] = $I->executeJS('const columns = Array.from(document.querySelectorAll(".board-column"));'
            .'return [columns.map(c => c.offsetHeight), columns.map(c => Math.round(c.getBoundingClientRect().bottom - c.querySelector(".board-drop-zone").getBoundingClientRect().bottom))];');
        $I->assertCount(2, $heights);
        $I->assertSame($heights[0], $heights[1]);
        $I->assertLessThanOrEqual(1, max($gaps));

        $this->drag(
            $I,
            $this->column($from)."//*[contains(@class, 'board-deal-card')]",
            $this->column($to)."//*[contains(@class, 'board-drop-zone')]"
        );
        $I->waitForText($deal, 10, $this->column($to));
        $I->waitForJS('return jQuery.active === 0;', 10);
        $I->wait(1); // the board saves with a plain XMLHttpRequest, which jQuery doesn't count

        // Still there after a reload, so the change was saved
        $I->reloadPage();
        $I->waitForText($deal, 15, $this->column($to));
        $I->dontSee($deal, $this->column($from));
        $I->takeNamedScreenshot('board_deal_moved');
    }

    public function lostStageAsksForReason(AcceptanceTester $I, PipelineStep $pipelines, DealStep $deals): void
    {
        $I->wantTo('Say why a deal was lost when it is dragged to a lost stage');

        $pipeline = $I->uniqueName('LostPipeline');
        $from     = $I->uniqueName('From');
        $lost     = $I->uniqueName('Lost');
        $pipelines->createPipeline($pipeline, '', [
            ['name' => $from, 'order' => 1, 'probability' => 10],
            ['name' => $lost, 'order' => 2, 'probability' => 0, 'type' => 'lost'],
        ]);
        $I->waitForElement('#pipeline-board', 15);
        $pipelineId = $I->grabFromCurrentUrl('~/view/(\d+)~');

        $deal = $I->uniqueName('LostDeal');
        $deals->createDeal($deal, $pipeline, $from, '1200');
        $I->waitForText($deal, 15, 'h1.page-header-title');

        $I->amOnPage(PipelinePage::viewURL((int) $pipelineId));
        $I->waitForText($deal, 15, $this->column($from));
        $I->hideDebugToolbar();
        $card = $this->column($from)."//*[contains(@class, 'board-deal-card')]";
        $zone = $this->column($lost)."//*[contains(@class, 'board-drop-zone')]";

        // Cancel: the deal goes back
        $this->drag($I, $card, $zone);
        $I->waitForText('Mark "'.$deal.'" as lost?', 10, '#deal-lost-dialog');
        $I->click('Cancel', '#deal-lost-dialog');
        $I->waitForText($deal, 10, $this->column($from));

        $this->drag($I, $card, $zone);
        $I->waitForElementVisible('#deal-lost-dialog', 10);
        $I->selectOption('#deal_lost_lostReason', 'No budget');
        $I->fillField('#deal_lost_lostComment', 'Maybe next year');
        $I->takeNamedScreenshot('board_lost_dialog');
        $I->click('Mark as lost', '#deal-lost-dialog');
        $I->waitForElementNotVisible('#deal-lost-dialog', 10);

        $I->reloadPage();
        $I->waitForText($deal, 15, $this->column($lost));
        $I->click($deal, $this->column($lost));
        $I->waitForElement('#deal-lost-reason', 15); // waitForText() fails at once when it isn't on the page yet
        $I->waitForText('No budget', 15, '#deal-lost-reason');
        $I->see('Maybe next year', '#deal-lost-reason');
        $I->see(date('Y'), '#deal-closed-at');
    }

    public function filterBoard(AcceptanceTester $I, PipelineStep $pipelines, DealStep $deals): void
    {
        $I->wantTo('Filter the board and move a card while a filter is on');

        $pipeline = $I->uniqueName('FilterPipeline');
        $from     = $I->uniqueName('From');
        $to       = $I->uniqueName('To');
        $pipelines->createPipeline($pipeline, '', [
            ['name' => $from, 'order' => 1, 'probability' => 10],
            ['name' => $to, 'order' => 2, 'probability' => 50],
        ]);
        $I->waitForElement('#pipeline-board', 15);
        $pipelineId = $I->grabFromCurrentUrl('~/view/(\d+)~');

        $small = $I->uniqueName('SmallDeal');
        $big   = $I->uniqueName('BigDeal');
        foreach ([$small => '100', $big => '5000'] as $deal => $amount) {
            $deals->createDeal($deal, $pipeline, $from, (string) $amount);
            $I->waitForText($deal, 15, 'h1.page-header-title');
        }

        $I->amOnPage(PipelinePage::viewURL((int) $pipelineId));
        $I->waitForText('Total: 5,100.00', 15, $this->column($from));
        $I->hideDebugToolbar();
        $I->click('#deal-filter-toggle');
        $I->waitForElementVisible('#deal-filter-min', 10);
        $I->fillField('#deal-filter-min', '1000');
        $I->click('Show deals', '#deal-filter-form');

        $I->waitForElement('#deal-filter-summary', 15);
        $I->waitForPageLoad();
        $I->see('1 of 2 deals', '#deal-filter-summary');
        $I->seeInCurrentUrl('?min=1000');
        $I->see('Total: 5,000.00', $this->column($from));
        $I->dontSee($small);

        $I->hideDebugToolbar();
        $this->drag(
            $I,
            $this->column($from)."//*[contains(@class, 'board-deal-card')]",
            $this->column($to)."//*[contains(@class, 'board-drop-zone')]"
        );
        $I->waitForText('Total: 5,000.00', 10, $this->column($to));
        $I->see('No matching deals', $this->column($from));
        $I->seeInCurrentUrl('?min=1000');
        $I->takeNamedScreenshot('board_filtered');
        $I->wait(1); // the board saves with a plain XMLHttpRequest

        $I->click('Clear filters');
        $I->waitForText($small, 15, $this->column($from));
        $I->see($big, $this->column($to));
    }

    /**
     * One continuous mouse gesture: Chrome doesn't start an HTML5 drag from the separate moves of dragAndDrop().
     */
    private function drag(AcceptanceTester $I, string $source, string $target): void
    {
        $I->executeInSelenium(static function (RemoteWebDriver $driver) use ($source, $target): void {
            $center = static function (string $xpath) use ($driver): array {
                $element  = $driver->findElement(WebDriverBy::xpath($xpath));
                $position = $element->getCoordinates()->inViewPort();

                return [
                    (int) ($position->getX() + $element->getSize()->getWidth() / 2),
                    (int) ($position->getY() + $element->getSize()->getHeight() / 2),
                ];
            };
            $move = static fn (int $x, int $y): array => [
                'type' => 'pointerMove', 'duration' => 150, 'x' => $x, 'y' => $y, 'origin' => 'viewport',
            ];
            [$fromX, $fromY] = $center($source);
            [$toX, $toY]     = $center($target);

            $driver->executeCustomCommand('/session/:sessionId/actions', 'POST', ['actions' => [[
                'type'       => 'pointer',
                'id'         => 'mouse',
                'parameters' => ['pointerType' => 'mouse'],
                'actions'    => [
                    $move($fromX, $fromY),
                    ['type' => 'pointerDown', 'button' => 0],
                    $move($fromX + 20, $fromY + 5),
                    $move($toX, $toY),
                    $move($toX + 5, $toY + 5),
                    ['type' => 'pointerUp', 'button' => 0],
                ],
            ]]]);
        });
    }

    private function column(string $stage): string
    {
        return "//*[@id='pipeline-board']//div[contains(@class, 'board-column')][.//h5[normalize-space()='{$stage}']]";
    }
}
