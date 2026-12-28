<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use Symfony\Component\DomCrawler\Crawler;

class StuckDealsTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    private Pipeline $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sales = $this->createPipeline();
        $this->stage($this->sales, 'Lead')->setDayLimit(1);
        $this->stage($this->sales, 'Proposal')->setDayLimit(10);
        $this->stage($this->sales, 'Won')->setDayLimit(1);

        $this->createDeal('Fresh', $this->sales, 'Lead')->setStageSince(new \DateTime('today'));
        $this->createDeal('Since yesterday', $this->sales, 'Lead')->setStageSince(new \DateTime('today -1 minute'));
        $this->createDeal('Nearly', $this->sales, 'Proposal')->setStageSince(new \DateTime('today -9 days'));
        $this->createDeal('Too long', $this->sales, 'Proposal')->setStageSince(new \DateTime('today -12 days'));
        $this->createDeal('Won long ago', $this->sales, 'Won')->setStageSince(new \DateTime('-100 days'));
        $this->em->flush();
    }

    public function testBoardShowsDaysAndWarnings(): void
    {
        $board = $this->client->request('GET', "/s/mautomic/pipelines/view/{$this->sales->getId()}");

        $this->assertSame([
            'Fresh'           => 'Today',
            'Since yesterday' => '1 day, limit 1',
            'Nearly'          => '9 days',
            'Too long'        => '12 days, limit 10',
            'Won long ago'    => '',
        ], array_replace(array_flip(['Fresh', 'Since yesterday', 'Nearly', 'Too long', 'Won long ago']), $this->daysOnCards($board)));
        $this->assertCount(2, $board->filter('.board-deal-card .crm-days--stuck'));
        $this->assertSame(['limit 1 day', 'limit 10 days'], $board->filter('.crm-board__limit')->each(static fn (Crawler $limit): string => $limit->text()));
    }

    public function testStuckFilterOnTheBoardAndTheList(): void
    {
        $board = $this->client->request('GET', "/s/mautomic/pipelines/view/{$this->sales->getId()}?stuck=1");
        $this->assertEqualsCanonicalizing(['Since yesterday', 'Too long'], array_keys($this->daysOnCards($board)));
        $this->assertStringContainsString('2 of 5 deals', $board->filter('#deal-filters')->text());
        $this->assertCount(1, $board->filter('#deal-filter-form input[name=stuck]'), 'Kept when another filter is added.');

        $list = $this->client->request('GET', '/s/mautomic/deals?stuck=1')->filter('#dealTable')->text();
        $this->assertStringContainsString('Too long', $list);
        $this->assertStringContainsString('12 days, limit 10', $list);
        $this->assertStringNotContainsString('Nearly', $list);
        $this->assertStringNotContainsString('Won long ago', $list);
    }

    public function testNothingIsStuckWithoutLimits(): void
    {
        foreach ($this->sales->getStages() as $stage) {
            $stage->setDayLimit(null);
            $this->em->persist($stage);
        }
        $this->em->flush();

        $board = $this->client->request('GET', "/s/mautomic/pipelines/view/{$this->sales->getId()}?stuck=1");

        $this->assertSame([], $this->daysOnCards($board));
    }

    public function testMovingADealStartsTheDaysAgain(): void
    {
        $deal  = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Too long']);
        $since = $deal->getStageSince()->getTimestamp();
        $this->setCsrfHeader();
        $this->client->request('POST', "/s/mautomic/deals/{$deal->getId()}/stage", ['stageId' => $this->stage($this->sales, 'Lead')->getId()], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        $this->assertResponseIsSuccessful($this->client->getResponse()->getContent());

        $this->em->refresh($deal);
        $this->assertSame(0, $deal->getDaysInStage());
        $this->assertFalse($deal->isStuck());

        $change = $this->em->getRepository(DealStageChange::class)->findOneBy(['deal' => $deal]);
        $this->assertSame($since, $change->getFromSince()->getTimestamp());

        $dashboard = $this->client->request('GET', '/s/mautomic/dashboard')->filter('#stage-times');
        $this->assertSame('Proposal1 deal, limit 10 days', $dashboard->filter('dt')->text());
        $this->assertSame('12 days', $dashboard->filter('dd')->text());
        $this->assertStringContainsString('1 stuck deal', $dashboard->text());
    }

    public function testEditingADealKeepsTheDays(): void
    {
        $deal    = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Too long']);
        $crawler = $this->client->request('GET', "/s/mautomic/deals/edit/{$deal->getId()}");
        $form    = $crawler->filter('form[name=deal]')->form();
        $form['deal[amount]']->setValue('77');
        $this->client->submit($form);

        $this->em->refresh($deal);
        $this->assertSame('77.00', $deal->getAmount());
        $this->assertSame(12, $deal->getDaysInStage());

        $page = $this->client->request('GET', "/s/mautomic/deals/view/{$deal->getId()}");
        $this->assertSame('12 days, limit 10', $page->filter('#deal-days td')->text());
    }

    public function testLimitIsSetInThePipeline(): void
    {
        $url  = "/s/mautomic/pipelines/edit/{$this->sales->getId()}";
        $form = $this->client->request('GET', $url)->filter('form[name=pipeline]')->form();
        $this->assertSame('1', $form['pipeline[stages][0][dayLimit]']->getValue());
        $form['pipeline[stages][0][dayLimit]']->setValue('0');
        $form['pipeline[stages][1][probability]']->setValue('500');
        $form['pipeline[stages][1][name]']->setValue('');
        $crawler = $this->client->submit($form);
        $this->assertStringContainsString('between 1 and 3650 days', $crawler->text());
        $this->assertStringContainsString('Probability must be between', $crawler->text());
        $this->assertStringContainsString('name is required', $crawler->text());

        // Lets go of the rejected values
        $this->em->clear();
        $this->sales = $this->em->getRepository(Pipeline::class)->find($this->sales->getId());
        $form = $this->client->request('GET', $url)->filter('form[name=pipeline]')->form();
        $form["pipeline[stages][{$this->stage($this->sales, 'Lead')->getId()}][dayLimit]"]->setValue('');
        $form["pipeline[stages][{$this->stage($this->sales, 'Proposal')->getId()}][dayLimit]"]->setValue('21');
        $this->client->submit($form);

        $this->assertNull($this->limit('Lead'));
        $this->assertSame(21, $this->limit('Proposal'));
    }

    private function limit(string $stage): ?int
    {
        $stage = $this->stage($this->sales, $stage);
        $this->em->refresh($stage);

        return $stage->getDayLimit();
    }

    /**
     * @return array<string, string> name of the deal => days on its card
     */
    private function daysOnCards(Crawler $board): array
    {
        $this->assertResponseIsSuccessful();
        $days = [];
        $board->filter('.board-deal-card')->each(static function (Crawler $card) use (&$days): void {
            $days[$card->filter('.crm-board__card-title')->text()] = $card->filter('.crm-board__card-days')->text('');
        });

        return $days;
    }
}
