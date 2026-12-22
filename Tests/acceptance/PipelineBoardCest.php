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
