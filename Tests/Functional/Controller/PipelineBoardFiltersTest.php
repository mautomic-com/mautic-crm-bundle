<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

class PipelineBoardFiltersTest extends MauticMysqlTestCase
{
    private Pipeline $pipeline;

    private User $admin;

    private User $sales;

    private Company $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $users       = $this->em->getRepository(User::class);
        $this->admin = $users->findOneBy(['username' => 'admin']);
        $this->sales = $users->findOneBy(['username' => 'sales']);

        $this->acme = new Company();
        $this->acme->setName('Acme <b>');
        $this->em->persist($this->acme);

        $this->pipeline = $this->createPipeline('Sales');
        $today          = new \DateTime('today');
        $this->createDeal('Mine now', $this->admin, '1000.00', $today, $this->acme);
        $this->createDeal('Mine later', $this->admin, '250.50', new \DateTime('first day of next month midnight'));
        $this->createDeal('Sales now', $this->sales, '9000.00', $today, null, 1);
        $this->createDeal('Bare');
        $this->createDeal('Unpublished', $this->admin, '1000.00', $today)->setIsPublished(false);
        $this->em->flush();
    }

    /**
     * @param array<string, string> $query
     * @param string[]              $expected
     */
    #[DataProvider('filters')]
    public function testFilters(array $query, array $expected): void
    {
        $board = $this->board($query);

        $this->assertEqualsCanonicalizing($expected, $this->cards($board));
        if ([] === $query) {
            $this->assertCount(0, $board->filter('#board-filter-summary'));
        } else {
            $this->assertStringContainsString(count($expected).' of 4 deals', $board->filter('#board-filter-summary')->text());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string[]}>
     */
    public static function filters(): iterable
    {
        yield 'none' => [[], ['Mine now', 'Mine later', 'Sales now', 'Bare']];
        yield 'owner' => [['owner' => 'admin'], ['Mine now', 'Mine later']];
        yield 'company' => [['company' => 'acme'], ['Mine now']];
        yield 'this month' => [['close' => 'this_month'], ['Mine now', 'Sales now']];
        yield 'next month' => [['close' => 'next_month'], ['Mine later']];
        yield 'dates, last day included' => [['from' => 'today', 'to' => 'today'], ['Mine now', 'Sales now']];
        yield 'amount, limits included' => [['min' => '250.50', 'max' => '1000'], ['Mine now', 'Mine later']];
        yield 'several' => [['owner' => 'admin', 'close' => 'this_month'], ['Mine now']];
        yield 'nothing fits' => [['min' => '10000'], []];
    }

    public function testColumnsAreCountedForTheFilters(): void
    {
        $columns = $this->board(['owner' => 'admin'])->filter('.board-column');

        $this->assertStringContainsString('2 deal(s)', $columns->eq(0)->text());
        $this->assertStringContainsString('Total: 1,250.50', $columns->eq(0)->text());
        $this->assertStringContainsString('0 deal(s)', $columns->eq(1)->text());
        $this->assertStringContainsString('No matching deals', $columns->eq(1)->text());
    }

    public function testChipsShowAndRemoveTheFilters(): void
    {
        $board = $this->board(['owner' => 'sales', 'company' => 'acme', 'min' => '5']);
        $chips = $board->filter('.crm-filters__chip');

        $this->assertStringContainsString('Owner: '.$this->sales->getName(), $chips->eq(0)->text());
        $this->assertStringContainsString('Company: Acme <b>', $chips->eq(1)->text());
        $this->assertStringEndsWith('?company='.$this->acme->getId().'&min=5', $chips->eq(0)->filter('a')->attr('href'));
        $this->assertStringEndsWith('/view/'.$this->pipeline->getId(), $board->filter('#board-filter-summary a')->attr('href'));
        $this->assertSame((string) $this->sales->getId(), $board->filter('#board-filter-owner option[selected]')->attr('value'));
    }

    public function testOnlyMineIsALinkThatWorksForColleaguesToo(): void
    {
        $link = $this->board(['min' => '5'])->filter('#board-filter-mine');
        $this->assertStringEndsWith('?min=5&owner='.$this->admin->getId(), $link->attr('href'));

        $board = $this->client->request('GET', $link->attr('href'));
        $this->assertEqualsCanonicalizing(['Mine now', 'Mine later'], $this->cards($board));
        $this->assertSame('true', $board->filter('#board-filter-mine')->attr('aria-current'));
        $this->assertStringEndsWith('?min=5', $board->filter('#board-filter-mine')->attr('href'));
    }

    public function testChoicesComeFromThisPipelineOnly(): void
    {
        $other = $this->createPipeline('Other');
        $this->em->flush();

        $board = $this->client->request('GET', '/s/mautomic/pipelines/view/'.$other->getId().'?owner='.$this->sales->getId());

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $board->filter('#board-filter-owner option'));
        $this->assertStringNotContainsString($this->sales->getName(), $board->filter('#board-filters')->text());
        $this->assertStringContainsString('not in this pipeline', $board->filter('.crm-filters__chip')->text());
    }

    /**
     * @param array<string, string> $query
     */
    private function board(array $query): Crawler
    {
        $values = [
            'admin' => (string) $this->admin->getId(),
            'sales' => (string) $this->sales->getId(),
            'acme'  => (string) $this->acme->getId(),
            'today' => date('Y-m-d'),
        ];
        $query = array_map(static fn (string $value): string => $values[$value] ?? $value, $query);
        $board = $this->client->request('GET', '/s/mautomic/pipelines/view/'.$this->pipeline->getId().'?'.http_build_query($query));
        $this->assertResponseIsSuccessful();

        return $board;
    }

    /**
     * @return string[]
     */
    private function cards(Crawler $board): array
    {
        return $board->filter('.crm-board__card-title')->each(static fn (Crawler $title): string => trim($title->text()));
    }

    private function createPipeline(string $name): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName($name);
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        foreach (['First', 'Second'] as $order => $stageName) {
            $stage = new Stage();
            $stage->setName($stageName);
            $stage->setPipeline($pipeline);
            $stage->setOrder($order);
            $stage->setProbability(50);
            $stage->setType('open');
            $this->em->persist($stage);
            $pipeline->addStage($stage);
        }

        return $pipeline;
    }

    private function createDeal(
        string $name,
        ?User $owner = null,
        ?string $amount = null,
        ?\DateTime $closeDate = null,
        ?Company $company = null,
        int $stage = 0,
    ): Deal {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($this->pipeline);
        $deal->setStage($this->pipeline->getStages()->toArray()[$stage]);
        $deal->setOwner($owner);
        $deal->setAmount($amount);
        $deal->setCloseDate($closeDate);
        $deal->setCompany($company);
        $deal->setIsPublished(true);
        $this->em->persist($deal);

        return $deal;
    }
}
