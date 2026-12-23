<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Membership\MembershipManager;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

class StageCampaignTest extends MauticMysqlTestCase
{
    /** @var array<string, Stage> */
    private array $stages = [];

    private Pipeline $pipeline;

    private Lead $primary;

    private Lead $second;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pipeline = new Pipeline();
        $this->pipeline->setName('New business');
        foreach (['Qualified', 'Proposal', 'Negotiation', 'Won'] as $order => $name) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setOrder($order);
            $stage->setType('Won' === $name ? 'won' : 'open');
            $this->pipeline->addStage($stage);
            $this->stages[$name] = $stage;
        }
        $this->em->persist($this->pipeline);
        $this->primary = $this->createContact('primary@example.com');
        $this->second  = $this->createContact('second@example.com');
        $this->deal    = $this->createDeal('Website rebuild', '-10 days');
        $this->deal->addPerson($this->second, DealContact::ROLE_CHAMPION);
        $this->em->persist($this->deal);
        $this->em->flush();
    }

    #[DataProvider('routeProvider')]
    public function testThePrimaryContactIsAddedAtOnce(string $route): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Proposal');

        $this->move('Proposal', $route);

        $this->assertSame(['primary@example.com' => 1], $this->getMembers($campaign));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routeProvider(): iterable
    {
        yield 'board' => ['board'];
        yield 'form' => ['form'];
        yield 'API' => ['api'];
        yield 'other code' => ['model'];
    }

    public function testANewDealAtTheStageCountsToo(): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Qualified');
        $deal     = $this->newDeal('New one');
        static::getContainer()->get(DealModel::class)->saveEntity($deal);

        $this->assertSame(['primary@example.com' => 1], $this->getMembers($campaign));

        // Only reaching the stage counts, not every change of the deal
        $this->removeMembers($campaign);
        $deal->setName('Renamed');
        static::getContainer()->get(DealModel::class)->saveEntity($deal);
        $this->assertSame([], $this->getMembers($campaign));
    }

    public function testAllPeopleOnTheDealCanBeAdded(): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Proposal');
        $this->stages['Proposal']->setAllPeople(true);
        $this->em->persist($this->stages['Proposal']);
        $this->em->flush();

        $this->move('Proposal');

        $this->assertSame(['primary@example.com' => 1, 'second@example.com' => 1], $this->getMembers($campaign));
    }

    public function testTheContactStaysInTheCampaignWhenTheDealMovesOn(): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Proposal');

        $this->move('Proposal');
        $this->move('Won');
        $this->testSymfonyCommand('mautic:segments:update');
        $this->testSymfonyCommand('mautic:campaigns:rebuild', ['--campaign-id' => $campaign->getId()]);

        $this->assertSame(['primary@example.com' => 1], $this->getMembers($campaign));
    }

    #[DataProvider('inactiveProvider')]
    public function testNothingHappensWithoutAnActiveCampaignOrPeople(string $case): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Proposal');
        if ('unpublished' === $case) {
            $campaign->setIsPublished(false);
        } elseif ('deleted' === $case) {
            $campaign->deleted = new \DateTime();
        } elseif ('no campaign' === $case) {
            $this->stages['Proposal']->setCampaign(null);
        } else {
            $this->deal->setContact(null);
            $this->connection->executeStatement('DELETE FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deal_contacts');
        }
        foreach ([$campaign, $this->stages['Proposal'], $this->deal] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->em->clear();

        $this->move('Proposal');

        $this->assertSame([], $this->getMembers($campaign));
        $this->assertSame('Proposal', $this->getStageName($this->deal));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inactiveProvider(): iterable
    {
        yield 'unpublished' => ['unpublished'];
        yield 'deleted' => ['deleted'];
        yield 'no campaign' => ['no campaign'];
        yield 'no people' => ['no people'];
    }

    public function testAContactStartsOverOnlyIfTheCampaignAllowsIt(): void
    {
        $once  = $this->createCampaign('Once', 'Proposal');
        $again = $this->createCampaign('Again', 'Negotiation', [], true);

        foreach (['Proposal', 'Negotiation', 'Proposal', 'Negotiation'] as $stage) {
            $this->move($stage);
        }

        $this->assertSame(['primary@example.com' => 1], $this->getMembers($once));
        $this->assertSame(['primary@example.com' => 2], $this->getMembers($again));
    }

    public function testAContactTakenOutByHandIsNotAddedBack(): void
    {
        $campaign = $this->createCampaign('Follow-up', 'Proposal', [], true);
        $this->move('Proposal');
        static::getContainer()->get(MembershipManager::class)->removeContact($this->em->find(Lead::class, $this->primary->getId()), $this->em->find(Campaign::class, $campaign->getId()));
        $this->em->clear();

        $this->move('Qualified');
        $this->move('Proposal');

        $this->assertSame([], $this->getMembers($campaign));
    }

    public function testTheCampaignWorksWithTheDealThatStartedItAndMovesItOn(): void
    {
        $newer    = $this->createDeal('Newer', 'now');
        $campaign = $this->createCampaign('Follow-up', 'Proposal', [
            ['deal.create_task', ['title' => 'Call', 'due_days' => 1, 'priority' => 'normal']],
            ['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]],
        ]);

        $this->move('Proposal');
        $this->runCampaign($campaign);

        $this->assertSame(['Negotiation', 'Qualified'], [$this->getStageName($this->deal), $this->getStageName($newer)]);
        $this->assertSame([$this->deal->getId()], $this->getTaskDeals());
    }

    public function testADecisionInTheCampaignReactsToTheSameChange(): void
    {
        $this->createCampaign('Follow-up', 'Proposal', [
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.create_task', ['title' => 'Call', 'due_days' => 1, 'priority' => 'normal']],
        ]);

        $this->move('Proposal');

        $this->assertSame([$this->deal->getId()], $this->getTaskDeals());
    }

    public function testCampaignsOfTwoStagesDoNotStartEachOtherForever(): void
    {
        $forth = $this->createCampaign('Forth', 'Proposal', [['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]]], true);
        $back  = $this->createCampaign('Back', 'Negotiation', [['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]]], true);

        $this->move('Proposal');
        for ($run = 0; $run < 4; ++$run) {
            $this->runCampaign($forth);
            $this->runCampaign($back);
        }

        $this->assertSame(['primary@example.com' => 1], $this->getMembers($forth));
        $this->assertSame(['primary@example.com' => 1], $this->getMembers($back));
        $this->assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deal_stage_changes'));
    }

    public function testACampaignThatCreatesDealsDoesNotStartItselfForever(): void
    {
        $campaign = $this->createCampaign('Creates deals', 'Proposal', [
            ['deal.create', ['name' => 'Another', 'pipeline' => $this->pipeline->getId(), 'stage' => $this->stages['Proposal']->getId()]],
        ], true);

        $this->move('Proposal');
        for ($run = 0; $run < 3; ++$run) {
            $this->runCampaign($campaign);
        }

        $this->assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals'));
    }

    public function testTheCampaignIsChosenInThePipelineSettings(): void
    {
        $published   = $this->createCampaign('Follow-up');
        $unpublished = $this->createCampaign('Old one', 'Negotiation');
        $unpublished->setIsPublished(false);
        $other = $this->createCampaign('Not chosen and unpublished');
        $other->setIsPublished(false);
        $this->em->persist($unpublished);
        $this->em->persist($other);
        $this->em->flush();
        $this->em->clear();

        $form = $this->client->request('GET', '/s/mautomic/pipelines/edit/'.$this->pipeline->getId());
        $this->assertResponseIsSuccessful();
        $field   = fn (string $stage, string $name): string => "pipeline[stages][{$this->stages[$stage]->getId()}][{$name}]";
        $options = static fn (string $stage): array => $form->filter("select[name='{$field($stage, 'campaign')}'] option")->each(static fn (Crawler $option): string => trim($option->text()));
        $this->assertSame(['None', 'Follow-up'], $options('Proposal'));
        $this->assertSame(['None', 'Follow-up', 'Old one (unpublished)'], $options('Negotiation'));

        $fields = $form->selectButton('Save')->form();
        $fields[$field('Proposal', 'campaign')]->setValue((string) $published->getId());
        $fields[$field('Proposal', 'allPeople')]->setValue('1');
        $this->client->submit($fields);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $proposal = $this->em->find(Stage::class, $this->stages['Proposal']->getId());
        $this->assertSame($published->getId(), $proposal->getCampaign()?->getId());
        $this->assertTrue($proposal->isAllPeople());
        $negotiation = $this->em->find(Stage::class, $this->stages['Negotiation']->getId());
        $this->assertSame($unpublished->getId(), $negotiation->getCampaign()?->getId());
        $this->assertFalse($negotiation->isAllPeople());
    }

    public function testANewStageInTheSettingsDoesNotOverwriteAnother(): void
    {
        $this->em->clear();
        $crawler = $this->client->request('GET', '/s/mautomic/pipelines/edit/'.$this->pipeline->getId());

        $next = (int) $crawler->filter('#pipeline-stages-container')->attr('data-index');
        $this->assertGreaterThan(max(array_map(static fn (Stage $stage): int => (int) $stage->getId(), $this->stages)), $next);
    }

    private function move(string $stage, string $route = 'board'): void
    {
        $id      = $this->deal->getId();
        $stageId = $this->stages[$stage]->getId();

        if ('model' === $route) {
            $this->deal->setStage($this->stages[$stage]);
            static::getContainer()->get(DealModel::class)->saveEntity($this->deal);

            return;
        }

        if ('board' === $route) {
            $this->setCsrfHeader();
            $this->client->xmlHttpRequest('POST', "/s/mautomic/deals/{$id}/stage", ['stageId' => $stageId]);
        } elseif ('api' === $route) {
            $this->client->request('PATCH', "/api/mautomic/deals/{$id}/edit", ['stage' => $stageId]);
        } else {
            $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$id)->selectButton('Save')->form();
            $form['deal[stage]']->setValue((string) $stageId);
            $this->client->submit($form);
        }
        $this->assertResponseIsSuccessful();
    }

    private function runCampaign(Campaign $campaign): void
    {
        $this->em->clear();
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
    }

    private function createContact(string $email): Lead
    {
        $contact = new Lead();
        $contact->setFirstname('Test');
        $contact->setEmail($email);
        $this->em->persist($contact);

        return $contact;
    }

    private function newDeal(string $name): Deal
    {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($this->pipeline);
        $deal->setStage($this->stages['Qualified']);
        $deal->setContact($this->primary);

        return $deal;
    }

    private function createDeal(string $name, string $added): Deal
    {
        $deal = $this->newDeal($name);
        $deal->setDateAdded(new \DateTime($added));
        $deal->setOwner($this->em->getRepository(User::class)->findOneBy(['username' => 'admin']));
        $this->em->persist($deal);
        $this->em->flush();

        return $deal;
    }

    /**
     * @param string|null                               $stage the stage that starts the campaign
     * @param list<array{string, array<string, mixed>}> $steps type and settings, each step follows the previous one
     */
    private function createCampaign(string $name, ?string $stage = null, array $steps = [], bool $allowRestart = false): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName($name);
        $campaign->setIsPublished(true);
        $campaign->setPublishUp(new \DateTime('-1 day'));
        $campaign->setAllowRestart($allowRestart);
        $this->em->persist($campaign);

        $parent = null;
        foreach ($steps as $order => [$type, $properties]) {
            $event = new Event();
            $event->setCampaign($campaign);
            $event->setName($type);
            $event->setType($type);
            $event->setEventType('deal.stage_changed' === $type ? Event::TYPE_DECISION : Event::TYPE_ACTION);
            $event->setProperties($properties);
            $event->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
            $event->setOrder($order + 1);
            if (null !== $parent) {
                $event->setParent($parent);
                $parent->addChild($event);
                if (Event::TYPE_DECISION === $parent->getEventType()) {
                    $event->setDecisionPath(Event::PATH_ACTION);
                }
            }
            $campaign->addEvent($order, $event);
            $this->em->persist($event);
            $parent = $event;
        }

        if (null !== $stage) {
            $this->stages[$stage]->setCampaign($campaign);
            $this->em->persist($this->stages[$stage]);
        }
        $this->em->flush();

        return $campaign;
    }

    /**
     * @return array<string, int> how many times each contact has started the campaign, by email
     */
    private function getMembers(Campaign $campaign): array
    {
        return array_map(intval(...), $this->connection->fetchAllKeyValue(
            'SELECT l.email, cl.rotation FROM '.MAUTIC_TABLE_PREFIX.'campaign_leads cl JOIN '.MAUTIC_TABLE_PREFIX.'leads l ON l.id = cl.lead_id WHERE cl.campaign_id = ? AND cl.manually_removed = 0 ORDER BY l.email',
            [$campaign->getId()]
        ));
    }

    private function removeMembers(Campaign $campaign): void
    {
        $this->connection->executeStatement('DELETE FROM '.MAUTIC_TABLE_PREFIX.'campaign_leads WHERE campaign_id = ?', [$campaign->getId()]);
    }

    private function getStageName(Deal $deal): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT s.name FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals d JOIN '.MAUTIC_TABLE_PREFIX.'mautomic_stages s ON s.id = d.stage_id WHERE d.id = ?',
            [$deal->getId()]
        );
    }

    /**
     * @return array<int|null>
     */
    private function getTaskDeals(): array
    {
        return array_map(static fn (Task $task): ?int => $task->getDeal()?->getId(), $this->em->getRepository(Task::class)->findAll());
    }
}
