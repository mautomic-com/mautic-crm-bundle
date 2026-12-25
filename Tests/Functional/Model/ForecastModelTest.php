<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Numbers of the dashboard and the forecast API.
 */
class ForecastModelTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    private Pipeline $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sales = $this->createPipeline();
        $renewals    = $this->createPipeline('Renewals');

        $this->createDeal('Late', $this->sales, 'Lead', null, '1000')->setCloseDate(new \DateTime('yesterday'));
        $this->createDeal('Big', $this->sales, 'Proposal', null, '3000')->setCloseDate(new \DateTime('tomorrow'));
        $this->createDeal('No amount', $this->sales, 'Proposal');
        $this->createDeal('Renewal', $renewals, 'Lead', null, '500', 'eur');
        $this->createDeal('Unpublished', $this->sales, 'Lead', null, '9999')->setIsPublished(false);
        $this->createDeal('In dollars', $this->sales, 'Lead', null, '70000', 'USD');
        $this->createDeal('Without currency', $this->sales, 'Lead', null, '80000', null);

        $won = $this->createDeal('Won now', $this->sales, 'Won', null, '800');
        $won->setClosedAt(new \DateTime());
        $won->setDateAdded(new \DateTime('-10 days'));
        $won = $this->createDeal('Won before', $this->sales, 'Won', null, '200');
        $closed = new \DateTime('first day of last month noon');
        $won->setClosedAt($closed);
        $won->setDateAdded((clone $closed)->modify('-20 days'));
        $this->createDeal('Lost now', $this->sales, 'Lost', null, '50')->setClosedAt(new \DateTime());
        $this->em->flush();
    }

    public function testForecastCoversOneCurrency(): void
    {
        $forecast = $this->forecast();

        $this->assertSame('EUR', $forecast['currency'], 'The most used one.');
        $this->assertSame(['EUR' => 7, '' => 1, 'USD' => 1], $forecast['currencies']);
        $this->assertEquals([
            'open_deals_count'  => 4,
            'open_deals_value'  => 4500,
            'weighted_forecast' => 1650,
            'won_count'         => 1,
            'won_value'         => 800,
            'lost_count'        => 1,
            'lost_value'        => 50,
            'win_rate'          => 50,
            'avg_deal_size'     => 500,
            'avg_sales_cycle'   => 15,
        ], $forecast['kpis']);

        $revenue = $forecast['revenue_over_time'];
        $this->assertCount(12, $revenue);
        $this->assertEquals(['month' => date('Y-m'), 'revenue' => 800, 'count' => 1], $revenue[11]);
        $this->assertEquals(200, $revenue[10]['revenue']);
        $this->assertSame(['Renewals: Lead 1', 'Sales: Lead 1', 'Sales: Proposal 2', 'Sales: Won 2', 'Sales: Lost 1'], array_map(
            static fn (array $stage): string => "{$stage['pipeline']}: {$stage['name']} {$stage['count']}",
            $forecast['deals_by_stage']
        ));

        $this->assertEquals(70000, $this->forecast(['currency' => 'usd'])['kpis']['open_deals_value']);
        $this->assertSame('EUR', $this->forecast(['currency' => 'PLN'])['currency'], 'No deals in this one.');
        $this->assertEquals(4000, $this->forecast(['pipeline' => $this->sales->getId()])['kpis']['open_deals_value']);
    }

    public function testDashboard(): void
    {
        $dashboard = $this->client->request('GET', '/s/mautomic/dashboard?pipeline='.$this->sales->getId());

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('4,000 EUR', $dashboard->filter('#kpi-open-deals')->text());
        $this->assertStringContainsString('Left out: 1 deal (no currency), 1 deal (USD)', $dashboard->filter('#other-currencies')->text());
        $this->assertSame(['Lead 1 deal 1,000 EUR', 'Proposal 2 deals 3,000 EUR'], $dashboard->filter('#open-pipeline dt')->each(
            static fn (Crawler $stage): string => $stage->innerText().' '.$stage->filter('small')->text().' '.$stage->nextAll()->first()->text()
        ));
        $this->assertStringContainsString('width: 100%', (string) $dashboard->filter('#open-pipeline .crm-bars__bar')->last()->attr('style'));
        $this->assertSame(['Late'], $this->names($dashboard, '#at-risk-deals'));
        $this->assertSame(['Big', 'Late', 'No amount'], $this->names($dashboard, '#top-deals'));
        $this->assertCount(12, $dashboard->filter('#won-per-month li'));
        $this->assertCount(0, $dashboard->filter('script[src*="cdn"]'));
    }

    public function testEmptyDashboard(): void
    {
        $dashboard = $this->client->request('GET', '/s/mautomic/dashboard?pipeline=999999');

        $this->assertResponseIsSuccessful();
        $this->assertSame('0', $dashboard->filter('#kpi-open-deals .crm-tile__value')->text());
        $this->assertStringContainsString('No deals here yet', $dashboard->filter('.crm-dashboard')->text());
    }

    /**
     * @return string[]
     */
    private function names(Crawler $dashboard, string $card): array
    {
        return $dashboard->filter($card.' tbody a')->each(static fn (Crawler $link): string => $link->text());
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<string, mixed>
     */
    private function forecast(array $query = []): array
    {
        $this->client->request('GET', '/api/mautomic/forecast?'.http_build_query($query));
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
