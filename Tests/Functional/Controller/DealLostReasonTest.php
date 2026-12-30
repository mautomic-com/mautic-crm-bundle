<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class DealLostReasonTest extends MauticMysqlTestCase
{
    /**
     * @var array<string, Stage>
     */
    private array $stages = [];

    private Pipeline $pipeline;

    private LostReason $price;

    private LostReason $silence;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();

        // The list a new installation starts with
        $this->em->createQuery('DELETE FROM '.LostReason::class)->execute();

        $this->pipeline = new Pipeline();
        $this->pipeline->setName('Sales');
        $this->pipeline->setIsPublished(true);
        $this->em->persist($this->pipeline);
        foreach (['Proposal' => 'open', 'Won' => 'won', 'Lost' => 'lost', 'Disqualified' => 'lost'] as $name => $type) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setOrder(\count($this->stages) + 1);
            $stage->setProbability(50);
            $stage->setType($type);
            $stage->setPipeline($this->pipeline);
            $this->pipeline->addStage($stage);
            $this->em->persist($stage);
            $this->stages[$name] = $stage;
        }

        $this->price   = $this->createReason('Price too high', 1);
        $this->silence = $this->createReason('No response', 2);
        $this->deal    = $this->createDeal('Customer portal', 'Proposal');
        $this->em->flush();
    }

    public function testDealIsNotLostWithoutReason(): void
    {
        $this->moveTo('Lost');
        $this->assertStringContainsString('Choose why the deal was lost.', (string) $this->client->getResponse()->getContent());
        $this->assertDeal('Proposal', null, null, false);

        // Not a reason on the list
        $this->moveTo('Lost', ['lostReason' => '999999']);
        $this->assertDeal('Proposal', null, null, false);
    }

    public function testBoardGetsAnErrorWithoutReason(): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', $this->stageUrl(), ['stageId' => $this->stages['Lost']->getId()]);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $this->assertFalse(json_decode((string) $response->getContent(), true)['success']);
        $this->assertDeal('Proposal', null, null, false);
    }

    public function testReasonCommentAndDateAreOnTheDealPage(): void
    {
        $this->moveTo('Lost', ['lostReason' => (string) $this->price->getId(), 'lostComment' => 'They needed on-site support.']);
        $this->assertDeal('Lost', 'Price too high', 'They needed on-site support.', true);

        $page = $this->openDeal();
        $this->assertStringContainsString(date('Y-m-d'), $page->filter('#deal-closed-at')->text());
        $this->assertStringContainsString('Price too high', $page->filter('#deal-lost-reason')->text());
        $this->assertStringContainsString('They needed on-site support.', $page->filter('#deal-lost-reason')->text());
    }

    public function testReopeningClearsReasonAndDate(): void
    {
        $this->moveTo('Lost', ['lostReason' => (string) $this->price->getId(), 'lostComment' => 'Too expensive']);
        $this->moveTo('Proposal');

        $this->assertDeal('Proposal', null, null, false);
        $this->assertCount(0, $this->openDeal()->filter('#deal-lost-reason, #deal-closed-at'));
    }

    public function testMovingBetweenLostStagesKeepsTheAnswer(): void
    {
        $this->moveTo('Lost', ['lostReason' => (string) $this->price->getId()]);
        $this->backdateClosing();
        $this->moveTo('Disqualified');

        $this->assertDeal('Disqualified', 'Price too high', null, true);
        $this->assertSame('2026-01-02', $this->closedOn());
    }

    public function testWonDealGetsADateButNoReason(): void
    {
        $this->moveTo('Won');
        $this->assertDeal('Won', null, null, true);
        $this->assertStringContainsString('Won on', $this->openDeal()->filter('#deal-closed-at')->text());

        // Another outcome is another date
        $this->backdateClosing();
        $this->moveTo('Lost', ['lostReason' => (string) $this->silence->getId()]);
        $this->assertDeal('Lost', 'No response', null, true);
        $this->assertNotSame('2026-01-02', $this->closedOn());
    }

    public function testOnlyTheMoveToALostStageAsks(): void
    {
        $asks = static fn (Crawler $page): array => $page->filter('#deal-stages form[data-ask-lost-reason] button')->extract(['_text']);

        $page = $this->openDeal();
        $this->assertSame(['Lost', 'Disqualified'], $asks($page));
        $this->assertSame(['Price too high', 'No response'], array_slice($page->filter('#deal-lost-dialog option')->extract(['_text']), 1));

        $this->moveTo('Lost', ['lostReason' => (string) $this->price->getId()]);
        $this->assertSame([], $asks($this->openDeal()));
    }

    public function testWithoutPublishedReasonsADealCanStillBeLost(): void
    {
        $this->price->setIsPublished(false);
        $this->silence->setIsPublished(false);
        $this->em->persist($this->price);
        $this->em->persist($this->silence);
        $this->em->flush();

        $this->moveTo('Lost', ['lostComment' => 'Company closed down']);

        $this->assertDeal('Lost', null, 'Company closed down', true);
        $this->assertStringContainsString('No reason given', $this->openDeal()->filter('#deal-lost-reason')->text());
    }

    public function testEditFormAsksForTheReasonToo(): void
    {
        $crawler = $this->submitEditForm(['deal[stage]' => (string) $this->stages['Lost']->getId()]);
        $this->assertStringContainsString('Choose why the deal was lost.', $crawler->filter('#deal-lost-fields')->text());
        $this->assertDeal('Proposal', null, null, false);

        $this->submitEditForm([
            'deal[stage]'      => (string) $this->stages['Lost']->getId(),
            'deal[lostReason]' => (string) $this->silence->getId(),
        ]);
        $this->assertDeal('Lost', 'No response', null, true);

        // Saving something else changes neither the reason nor the date
        $this->backdateClosing();
        $this->submitEditForm(['deal[name]' => 'Renamed']);
        $this->assertDeal('Lost', 'No response', null, true);
        $this->assertSame('2026-01-02', $this->closedOn());

        $this->submitEditForm(['deal[stage]' => (string) $this->stages['Proposal']->getId()]);
        $this->assertDeal('Proposal', null, null, false);
    }

    public function testApiAcceptsALostDealWithoutReason(): void
    {
        $this->client->request('PATCH', '/api/mautomic/deals/'.$this->deal->getId().'/edit', ['stage' => $this->stages['Lost']->getId()]);

        $this->assertResponseIsSuccessful();
        $deal = json_decode((string) $this->client->getResponse()->getContent(), true)['deal'];
        $this->assertNull($deal['lostReason']);
        $this->assertNotNull($deal['closedAt']);
        $this->assertDeal('Lost', null, null, true);
        $this->assertStringContainsString('No reason given', $this->openDeal()->filter('#deal-lost-reason')->text());

        // Such a deal can still be edited without giving a reason
        $this->submitEditForm(['deal[name]' => 'Renamed']);
        $this->assertSame('Renamed', $this->connection->fetchOne('SELECT name FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals WHERE id = ?', [$this->deal->getId()]));
    }

    public function testApiReadsAndWritesTheReason(): void
    {
        $this->client->request('PATCH', '/api/mautomic/deals/'.$this->deal->getId().'/edit', [
            'stage'       => $this->stages['Lost']->getId(),
            'lostReason'  => $this->price->getId(),
            'lostComment' => 'Imported',
        ]);

        $this->assertResponseIsSuccessful();
        $deal = json_decode((string) $this->client->getResponse()->getContent(), true)['deal'];
        $this->assertSame('Price too high', $deal['lostReason']['name']);
        $this->assertSame('Imported', $deal['lostComment']);
    }

    public function testDashboardShowsTheMostCommonReasons(): void
    {
        foreach ([$this->price, $this->silence, $this->silence, null] as $reason) {
            $deal = $this->createDeal('Lost deal', 'Lost');
            $deal->setLostReason($reason);
            $deal->setClosedAt(new \DateTime('-1 month'));
        }
        // Too long ago
        $deal = $this->createDeal('Old deal', 'Lost');
        $deal->setLostReason($this->price);
        $deal->setClosedAt(new \DateTime('-13 months'));
        // The first day the other charts don't count either
        $deal = $this->createDeal('Just before the year', 'Lost');
        $deal->setLostReason($this->price);
        $deal->setClosedAt(new \DateTime('first day of -11 months midnight -1 second'));
        $this->em->flush();

        $rows = $this->client->request('GET', '/s/mautomic/dashboard')->filter('#lost-reasons dt')
            ->each(static fn (Crawler $row): array => [trim($row->innerText()), $row->nextAll()->first()->text(), $row->filter('small')->text()]);

        $this->assertSame(['No response', '50%', '2 deals'], $rows[0]);
        $this->assertEqualsCanonicalizing([['Price too high', '25%', '1 deal'], ['No reason given', '25%', '1 deal']], [$rows[1], $rows[2]]);
        $this->assertCount(3, $rows);

        $this->client->request('GET', '/s/mautomic/dashboard?pipeline=999999');
        $this->assertStringContainsString('No lost deals in the last 12 months.', (string) $this->client->getResponse()->getContent());
    }

    /**
     * As in the browser: "All pipelines" sends an empty value.
     */
    public function testDashboardFiltersCanBeSubmitted(): void
    {
        $this->deal->setCurrency('EUR');
        $this->createDeal('Another currency', 'Proposal')->setCurrency('PLN');
        $this->em->flush();

        $form = $this->client->request('GET', '/s/mautomic/dashboard')->filter('.crm-dashboard-filters')->form();
        foreach (['', (string) $this->pipeline->getId(), ''] as $pipeline) {
            $form['pipeline']->setValue($pipeline);
            $form['currency']->setValue('PLN');
            $page = $this->client->submit($form);
            $this->assertResponseIsSuccessful();
            $this->assertSame($pipeline, $page->filter('.crm-dashboard-filters')->form()['pipeline']->getValue());
            $this->assertSame('PLN', $page->filter('#currency-filter option[selected]')->attr('value'));
            $form = $page->filter('.crm-dashboard-filters')->form();
        }

        $this->client->request('GET', '/api/mautomic/forecast?pipeline=');
        $this->assertResponseIsSuccessful();
    }

    public function testDeletingAReasonKeepsTheDeal(): void
    {
        $this->moveTo('Lost', ['lostReason' => (string) $this->price->getId()]);

        $this->client->request('POST', '/s/mautomic-crm/settings/lost-reasons/delete/'.$this->price->getId());

        $this->assertDeal('Lost', null, null, true);
    }

    /**
     * @param array<string, string>|null $answer
     */
    private function moveTo(string $stage, ?array $answer = null): void
    {
        $data = ['stageId' => $this->stages[$stage]->getId()];
        if (null !== $answer) {
            $data['deal_lost'] = $answer;
        }

        $this->client->request('POST', $this->stageUrl(), $data);
    }

    private function stageUrl(): string
    {
        return '/s/mautomic/deals/'.$this->deal->getId().'/stage';
    }

    private function openDeal(): Crawler
    {
        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$this->deal->getId());
        $this->assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @param array<string, string> $values
     */
    private function submitEditForm(array $values): Crawler
    {
        $crawler = $this->client->request('GET', '/s/mautomic/deals/edit/'.$this->deal->getId());
        $this->assertResponseIsSuccessful();

        return $this->client->submit($crawler->filter('form[name="deal"]')->form($values));
    }

    private function assertDeal(string $stage, ?string $reason, ?string $comment, bool $isClosed): void
    {
        $prefix = MAUTIC_TABLE_PREFIX;
        $row    = $this->connection->fetchAssociative(
            "SELECT s.name AS stage, r.name AS reason, d.lost_comment AS comment, d.closed_at IS NOT NULL AS closed
             FROM {$prefix}mautomic_deals d
             INNER JOIN {$prefix}mautomic_stages s ON s.id = d.stage_id
             LEFT JOIN {$prefix}mautomic_lost_reasons r ON r.id = d.lost_reason_id
             WHERE d.id = ?",
            [$this->deal->getId()]
        );

        $this->assertSame([$stage, $reason, $comment, $isClosed], [$row['stage'], $row['reason'], $row['comment'], (bool) $row['closed']]);
    }

    private function backdateClosing(): void
    {
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX."mautomic_deals SET closed_at = '2026-01-02 12:00:00' WHERE id = ?", [$this->deal->getId()]);
        $this->em->refresh($this->deal);
    }

    private function closedOn(): string
    {
        return substr((string) $this->connection->fetchOne('SELECT closed_at FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals WHERE id = ?', [$this->deal->getId()]), 0, 10);
    }

    private function createReason(string $name, int $order): LostReason
    {
        $reason = new LostReason();
        $reason->setName($name);
        $reason->setOrder($order);
        $reason->setIsPublished(true);
        $this->em->persist($reason);

        return $reason;
    }

    private function createDeal(string $name, string $stage): Deal
    {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($this->pipeline);
        $deal->setStage($this->stages[$stage]);
        $deal->setIsPublished(true);
        $this->em->persist($deal);

        return $deal;
    }
}
