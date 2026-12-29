<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Goal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;

class GoalTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private Pipeline $pipeline;

    private User $julia;

    private User $adam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pipeline = $this->createPipeline();
        $this->julia    = $this->createUser('julia', self::OWN);
        $this->adam     = $this->createUser('adam', self::OWN);
    }

    public function testProgressOfTheTeam(): void
    {
        $this->win($this->julia, '32000');
        $this->win($this->julia, '7000', 'USD');
        $this->win($this->julia, '500', 'EUR', 'first day of last month noon');
        $this->createDeal('Planned', $this->pipeline, 'Proposal', $this->julia, '10000')->setCloseDate(new \DateTime('last day of this month'));
        $this->createDeal('Next year', $this->pipeline, 'Proposal', $this->julia, '90000')->setCloseDate(new \DateTime('+13 months'));
        // Without an owner the deal belongs to whoever created it
        $this->createDeal('Created', $this->pipeline, 'Won', null, '18000', 'EUR', $this->adam)->setClosedAt(new \DateTime());
        $this->em->flush();

        $page = $this->client->request('GET', '/s/mautomic/dashboard');
        $this->assertStringContainsString('No goals for this period.', $page->filter('#crm-goals')->text());

        $page = $this->saveGoals([$this->julia->getId() => ['40,000', 'eur', 'month'], $this->adam->getId() => ['120000', 'EUR', 'quarter']]);
        $this->assertSame([
            'Team 50,000 of 80,000 EUR 62% · 30,000 EUR to go · 5,000 EUR expected from open deals',
            'Julia Test 32,000 of 40,000 EUR 80% · 8,000 EUR to go · 5,000 EUR expected from open deals · 7,000 USD won in another currency isn\'t counted',
            'Adam Test 18,000 of 40,000 EUR 45% · 22,000 EUR to go · 0 EUR expected from open deals',
        ], $this->rows($page));

        // One more deal, and the bar grows by its amount
        $this->win($this->em->find(User::class, $this->julia->getId()), '10000');
        $this->em->flush();
        $page = $this->client->request('GET', '/s/mautomic/dashboard');
        $this->assertStringContainsString('Julia Test 42,000 of 40,000 EUR 105% · goal reached', $this->rows($page)[1]);

        $page = $this->client->request('GET', '/s/mautomic/dashboard?goals=quarter');
        $this->assertStringContainsString('of 240,000 EUR', $this->rows($page)[0]);
        $page = $this->client->request('GET', '/s/mautomic/dashboard?goals=last_month');
        $this->assertStringContainsString('Julia Test 500 of 40,000 EUR 1% · 39,500 EUR short', implode('|', $this->rows($page)));
    }

    public function testAnotherPipelineKeepsThePeriodOfTheGoals(): void
    {
        $this->em->flush();
        $page = $this->client->request('GET', '/s/mautomic/dashboard?goals=quarter');
        $this->assertSame('quarter', $page->filter('.crm-dashboard-filters input[name=goals]')->attr('value'));

        $page = $this->client->request('GET', '/s/mautomic/dashboard');
        $this->assertCount(0, $page->filter('.crm-dashboard-filters input[name=goals]'));
    }

    public function testOnlyTheOwnGoalOfASalesperson(): void
    {
        $this->win($this->julia, '100');
        $this->win($this->adam, '200');
        $this->em->flush();
        $this->saveGoals([$this->julia->getId() => ['1000', 'EUR', 'month'], $this->adam->getId() => ['1000', 'EUR', 'month']]);

        $this->loginAs($this->julia);
        $page = $this->client->request('GET', '/s/mautomic/dashboard');
        $rows = $this->rows($page);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('Julia Test 100 of 1,000 EUR', $rows[0]);
        $this->assertStringNotContainsString('Adam', $page->filter('.crm-dashboard')->text());
        $this->assertStringNotContainsString('Edit goals', $page->text());
        $this->client->request('GET', '/s/mautomic/goals');
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testEarlierMonthsKeepTheirGoal(): void
    {
        $old = new Goal($this->julia, new \DateTime('first day of this month midnight -3 months'));
        $this->em->persist($old->set('1000', 'EUR', 'month'));
        $this->em->flush();

        $this->saveGoals([$this->julia->getId() => ['2000', 'EUR', 'month']]);
        $this->assertStringContainsString('of 2,000 EUR', $this->rows($this->client->request('GET', '/s/mautomic/dashboard'))[0]);
        $this->assertStringContainsString('of 1,000 EUR', $this->rows($this->client->request('GET', '/s/mautomic/dashboard?goals=last_month'))[0]);

        // Changed again in the same month
        $this->saveGoals([$this->julia->getId() => ['3000', 'EUR', 'month']]);
        $this->assertCount(2, $this->em->getRepository(Goal::class)->findAll());

        // An empty amount ends it
        $this->assertSame([], $this->rows($this->saveGoals([$this->julia->getId() => ['', 'EUR', 'month']])));
        $this->assertStringContainsString('of 1,000 EUR', $this->rows($this->client->request('GET', '/s/mautomic/dashboard?goals=last_month'))[0]);
    }

    public function testWrongValuesAreNotSaved(): void
    {
        $page = $this->saveGoals([$this->julia->getId() => ['a lot', 'EUR', 'month'], $this->adam->getId() => ['5', 'EUR', 'month']]);

        $this->assertStringContainsString('An amount must be a number', $page->filter('.alert-danger')->text());
        $this->assertSame('a lot', $page->filter('#goal-'.$this->julia->getId())->attr('value'));
        $this->assertCount(0, $this->em->getRepository(Goal::class)->findAll());
    }

    public function testAmountsAsPeopleWriteThem(): void
    {
        $this->saveGoals([$this->julia->getId() => ['1 000,50', 'EUR', 'month'], $this->adam->getId() => ['40,000', 'EUR', 'month']]);

        $amounts = array_map(static fn (Goal $goal): float => (float) $goal->getAmount(), $this->em->getRepository(Goal::class)->findAll());
        sort($amounts);
        $this->assertSame([1000.5, 40000.0], $amounts);
    }

    private function win(User $user, string $amount, string $currency = 'EUR', string $when = 'now'): void
    {
        $this->createDeal('Won '.$amount, $this->pipeline, 'Won', $user, $amount, $currency)->setClosedAt(new \DateTime($when));
    }

    /**
     * @param array<int, array{string, string, string}> $goals
     */
    private function saveGoals(array $goals): Crawler
    {
        $form   = $this->client->request('GET', '/s/mautomic/goals')->filter('form#crm-goals')->form();
        $values = [];
        foreach ($goals as $id => [$amount, $currency, $period]) {
            $values += ["goals[$id][amount]" => $amount, "goals[$id][currency]" => $currency, "goals[$id][period]" => $period];
        }

        return $this->client->submit($form, $values);
    }

    /**
     * @return string[]
     */
    private function rows(Crawler $page): array
    {
        return $page->filter('#crm-goals .crm-goal')->each(static fn (Crawler $row): string => $row->text());
    }
}
