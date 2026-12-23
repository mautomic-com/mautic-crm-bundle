<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignContact;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Runs real campaigns with "Create task" and "Move deal", as cron does or after a deal is moved on the board.
 */
class CampaignDealActionTest extends MauticMysqlTestCase
{
    /** @var array<string, Stage> */
    private array $stages = [];

    private Lead $contact;

    private User $admin;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPipeline('New business', ['Qualified' => 'open', 'Proposal' => 'open', 'Negotiation' => 'open', 'Won' => 'won']);
        $this->createPipeline('Renewals', ['Due' => 'open', 'Renewed' => 'won']);
        $this->admin   = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->sales   = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        $this->contact = $this->createContact('anna@example.com', 'Anna');
        $this->em->flush();
    }

    public function testATaskGoesToTheOwnerOfTheDeal(): void
    {
        $this->sales->setTimezone('America/New_York');
        $this->em->persist($this->sales);
        $deal = $this->createDeal('Website rebuild', 'Qualified', $this->sales);
        $this->runCampaign($this->createCampaign([
            ['deal.create_task', ['title' => 'Call {contactfield=firstname} about the proposal', 'due_days' => 2, 'priority' => 'high']],
        ]));

        $task = $this->getTasks()[0];
        $this->assertSame('Call Anna about the proposal', $task->getTitle());
        $this->assertSame('high', $task->getPriority());
        $this->assertSame('open', $task->getStatus());
        $this->assertSame($deal->getId(), $task->getDeal()?->getId());
        $this->assertSame($this->contact->getId(), $task->getContact()?->getId());
        $this->assertSame($this->sales->getId(), $task->getOwner()?->getId());

        // The end of the day where the owner is
        $due = \DateTime::createFromInterface($task->getDueDate())->setTimezone(new \DateTimeZone('America/New_York'));
        $this->assertSame((new \DateTime('+2 days', new \DateTimeZone('America/New_York')))->format('Y-m-d').' 23:59', $due->format('Y-m-d H:i'));
    }

    public function testATaskCanGoToAChosenPersonAndPipeline(): void
    {
        $renewal = $this->createDeal('Renewal', 'Due', $this->sales, '-1 month');
        $this->createDeal('Website rebuild', 'Qualified', $this->sales);
        $this->runCampaign($this->createCampaign([
            ['deal.create_task', ['title' => 'Check', 'due_days' => 0, 'priority' => 'normal', 'owner' => $this->admin->getId(), 'pipeline' => $this->stages['Due']->getPipeline()->getId()]],
        ]));

        $task = $this->getTasks()[0];
        $this->assertSame($renewal->getId(), $task->getDeal()?->getId());
        $this->assertSame($this->admin->getId(), $task->getOwner()?->getId());
        $this->assertGreaterThan(new \DateTime(), $task->getDueDate(), 'A task for today is not overdue at once');
    }

    public function testWithoutAnOpenDealTheTaskGoesToTheOwnerOfTheContact(): void
    {
        $this->createDeal('Closed', 'Won', $this->admin);
        $this->contact->setOwner($this->sales);
        $this->em->persist($this->contact);
        $this->em->flush();
        $this->runCampaign($this->createCampaign([['deal.create_task', ['title' => 'Call', 'due_days' => 1, 'priority' => 'normal']]]));

        $task = $this->getTasks()[0];
        $this->assertNull($task->getDeal());
        $this->assertSame($this->contact->getId(), $task->getContact()?->getId());
        $this->assertSame($this->sales->getId(), $task->getOwner()?->getId());
    }

    public function testTheNewestOpenDealInThePipelineIsMoved(): void
    {
        $deals = [
            'older'       => $this->createDeal('Older', 'Qualified', null, '-10 days'),
            'newest'      => $this->createDeal('Newest', 'Qualified', null, '-5 days'),
            'closed'      => $this->createDeal('Closed', 'Won', null, '-1 day'),
            'pipeline'    => $this->createDeal('Another pipeline', 'Due', null, '-1 day'),
            'unpublished' => $this->createDeal('Unpublished', 'Qualified', null, '-1 day')->setIsPublished(false),
        ];
        $this->em->persist($deals['unpublished']);
        $this->em->flush();
        $this->runCampaign($this->createCampaign([['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]]]));

        $this->assertSame(
            ['older' => 'Qualified', 'newest' => 'Proposal', 'closed' => 'Won', 'pipeline' => 'Due', 'unpublished' => 'Qualified'],
            array_map(fn (Deal $deal): ?string => $this->getStageName($deal), $deals)
        );
    }

    public function testTheTimelineNamesTheCampaign(): void
    {
        $deal = $this->createDeal('Website rebuild', 'Qualified');
        $this->runCampaign($this->createCampaign([['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]]], 'Proposal follow-up'));

        $crawler = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertStringContainsString('Campaign: Proposal follow-up', $crawler->filter('#deal-timeline [data-type=stage]')->text());
    }

    public function testWithoutADealTheCampaignGoesOnAndItsLogSaysWhy(): void
    {
        $campaign = $this->createCampaign([
            ['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.create_task', ['title' => 'Create a deal', 'due_days' => 1, 'priority' => 'normal']],
        ]);
        $this->runCampaign($campaign);

        $this->assertSame('Nothing was moved: there is no open deal in the pipeline "New business".', $this->getReason($campaign, 'deal.move'));
        $this->assertCount(1, $this->getTasks());
    }

    public function testEveryContactOfABatchIsHandled(): void
    {
        $first  = $this->createDeal('First', 'Qualified');
        $second = $this->createContact('ben@example.com', 'Ben');
        $third  = $this->createContact('carol@example.com', 'Carol');
        $deal   = $this->createDeal('Second', 'Qualified', null, 'now', $second);
        $this->em->flush();
        $contacts = [$this->contact, $second, $third];
        // The campaign that moves the deals makes this one react in the middle of its batch
        $reacts = $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.create_task', ['title' => 'Call {contactfield=firstname}', 'due_days' => 1, 'priority' => 'normal']],
        ], 'Reacts', $contacts);
        $moves = $this->createCampaign([
            ['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.create_task', ['title' => 'Moved {contactfield=firstname}', 'due_days' => 1, 'priority' => 'normal']],
        ], 'Moves', $contacts);

        $this->runCampaign($moves);

        $this->assertSame(['Proposal', 'Proposal'], [$this->getStageName($first), $this->getStageName($deal)]);
        $titles = array_map(static fn (Task $task): ?string => $task->getTitle(), $this->getTasks());
        sort($titles);
        $this->assertSame(['Call Anna', 'Call Ben', 'Moved Anna', 'Moved Ben', 'Moved Carol'], $titles);
        $this->assertSame(6, $this->countLogs($moves));
        $this->assertSame(4, $this->countLogs($reacts));

        // Nothing is left for the next cron run
        $this->runCampaign($moves);
        $this->runCampaign($reacts);
        $this->assertCount(5, $this->getTasks());
    }

    public function testADealMovedOnTheBoardGoesOnToTheNextStage(): void
    {
        $deal = $this->createDeal('Website rebuild', 'Qualified', $this->sales);
        $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.create_task', ['title' => 'Call', 'due_days' => 1, 'priority' => 'normal']],
            ['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]],
        ]);

        $this->moveOnBoard($deal, 'Proposal');

        $this->assertSame('Negotiation', $this->getStageName($deal));
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($this->stages['Negotiation']->getId(), $answer['stageId'], 'The board puts the card in the right column');
        $this->assertCount(1, $this->getTasks());
    }

    public function testActionsUseTheDealThatChangedItsStage(): void
    {
        $moved  = $this->createDeal('Moved', 'Qualified', $this->sales, '-10 days');
        $newer  = $this->createDeal('Newer', 'Qualified', $this->admin);
        $action = ['deal.create_task', ['title' => 'Call', 'due_days' => 1, 'priority' => 'normal']];
        $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            $action,
            ['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]],
        ]);
        $this->createCampaign([['deal.stage_changed', ['to_stage' => $this->stages['Won']->getId()]], $action]);

        $this->moveOnBoard($moved, 'Proposal');
        $this->assertSame(['Negotiation', 'Qualified'], [$this->getStageName($moved), $this->getStageName($newer)]);

        // A deal that has just been won is still the one the task is about
        $this->moveOnBoard($moved, 'Won');
        $this->assertSame([$moved->getId(), $moved->getId()], array_map(static fn (Task $task): ?int => $task->getDeal()?->getId(), $this->getTasks()));
    }

    public function testADelayedActionStillUsesThatDealAndNoOther(): void
    {
        $moved    = $this->createDeal('Moved', 'Qualified', $this->sales, '-10 days');
        $newer    = $this->createDeal('Newer', 'Qualified');
        $campaign = $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]],
        ], 'Later', null, 3);
        $this->moveOnBoard($moved, 'Proposal');
        $this->assertSame('Proposal', $this->getStageName($moved));

        // Three days later, the deal has been won
        $this->moveOnBoard($moved, 'Won');
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'campaign_lead_event_log SET trigger_date = ?, date_triggered = ? WHERE is_scheduled = 1', ['2020-01-04', '2020-01-01']);
        $this->em->clear();
        $this->runCampaign($campaign);

        $this->assertSame(['Won', 'Qualified'], [$this->getStageName($moved), $this->getStageName($newer)]);
        $this->assertSame('Nothing was moved: there is no open deal in the pipeline "New business".', $this->getReason($campaign, 'deal.move'));
    }

    public function testTwoCampaignsDoNotMoveADealBackAndForthForever(): void
    {
        $deal = $this->createDeal('Website rebuild', 'Qualified');
        $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Proposal']->getId()]],
            ['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]],
        ], 'Forth');
        $this->createCampaign([
            ['deal.stage_changed', ['to_stage' => $this->stages['Negotiation']->getId()]],
            ['deal.move', ['to_stage' => $this->stages['Proposal']->getId()]],
        ], 'Back');
        $this->moveOnBoard($deal, 'Proposal');
        $this->assertSame(['Qualified > Proposal', 'Proposal > Negotiation', 'Negotiation > Proposal'], $this->getMoves($deal));

        // A third campaign would start the circle again, also hours later
        $again = $this->createCampaign([['deal.move', ['to_stage' => $this->stages['Negotiation']->getId()]]], 'Again');
        $this->runCampaign($again);
        $this->assertSame('Proposal', $this->getStageName($deal));
        $this->assertSame(
            '"Website rebuild" was not moved: campaigns have already moved it from "Proposal" to "Negotiation". They can do it again after a person moves the deal.',
            $this->getReason($again, 'deal.move')
        );
    }

    public function testCampaignsMayRepeatAMoveAfterAPersonMovesTheDeal(): void
    {
        $deal  = $this->createDeal('Website rebuild', 'Qualified');
        $model = static::getContainer()->get(DealModel::class);
        $this->assertTrue($model->moveByCampaign($deal, $this->stages['Proposal'], 'A'));
        $this->assertTrue($model->moveByCampaign($deal, $this->stages['Proposal'], 'A'), 'Already there');
        $this->assertTrue($model->moveByCampaign($deal, $this->stages['Qualified'], 'B'));
        $this->assertFalse($model->moveByCampaign($deal, $this->stages['Proposal'], 'A'));

        $this->moveOnBoard($deal, 'Negotiation');
        $this->moveOnBoard($deal, 'Qualified');

        $this->assertTrue($model->moveByCampaign($this->em->find(Deal::class, $deal->getId()), $this->em->find(Stage::class, $this->stages['Proposal']->getId()), 'A'));
    }

    public function testTheBuilderShowsTheActions(): void
    {
        $task = $this->getActionForm('deal.create_task');
        $this->assertSame('Owner of the deal', trim($task->filter('select[name="campaignevent[properties][owner]"] option')->first()->text()));
        $this->assertSame('1', $task->filter('input[name="campaignevent[properties][due_days]"]')->attr('value'));
        $this->assertSame('normal', $task->filter('select[name="campaignevent[properties][priority]"] option[selected]')->attr('value'));
        $this->assertSame(
            ['Any pipeline', 'New business', 'Renewals'],
            $task->filter('select[name="campaignevent[properties][pipeline]"] option')->each(static fn (Crawler $option): string => trim($option->text()))
        );

        $move = $this->getActionForm('deal.move');
        $this->assertSame('Choose a stage', trim($move->filter('select[name="campaignevent[properties][to_stage]"] option')->first()->text()));
        $this->assertStringContainsString('New business > Proposal', $move->filter('select[name="campaignevent[properties][to_stage]"]')->text());
    }

    private function getActionForm(string $type): Crawler
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('GET', "/s/campaigns/events/new?campaignId=mautic_1&type={$type}&eventType=action&anchor=leadsource&anchorEventType=source");
        $this->assertResponseIsSuccessful();
        $html = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['newContent'] ?? '');

        return (new Crawler($html, 'https://localhost'))->filter('form[name=campaignevent]');
    }

    /**
     * @param array<string, string> $stages type by name
     */
    private function createPipeline(string $name, array $stages): void
    {
        $pipeline = new Pipeline();
        $pipeline->setName($name);
        $order = 0;
        foreach ($stages as $stageName => $type) {
            $stage = new Stage();
            $stage->setName($stageName);
            $stage->setOrder($order++);
            $stage->setType($type);
            $pipeline->addStage($stage);
            $this->stages[$stageName] = $stage;
        }
        $this->em->persist($pipeline);
    }

    private function createContact(string $email, string $firstName): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstName);
        $contact->setEmail($email);
        $this->em->persist($contact);

        return $contact;
    }

    /**
     * @param Lead|null $contact the primary contact, Anna by default
     */
    private function createDeal(string $name, string $stage, ?User $owner = null, string $added = 'now', ?Lead $contact = null): Deal
    {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($this->stages[$stage]->getPipeline());
        $deal->setStage($this->stages[$stage]);
        $deal->setOwner($owner);
        $deal->setDateAdded(new \DateTime($added));
        $deal->addPerson($contact ?? $this->contact, DealContact::ROLE_CHAMPION);
        $deal->setContact($contact ?? $this->contact);
        $this->em->persist($deal);
        $this->em->flush();

        return $deal;
    }

    /**
     * @param list<array{string, array<string, mixed>}> $steps    type and settings, each step follows the previous one
     * @param Lead[]|null                               $contacts
     */
    private function createCampaign(array $steps, string $name = 'Follow-up', ?array $contacts = null, int $waitDays = 0): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName($name);
        $campaign->setIsPublished(true);
        $campaign->setPublishUp(new \DateTime('-1 day'));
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
            if (0 !== $waitDays && Event::TYPE_ACTION === $event->getEventType()) {
                $event->setTriggerMode(Event::TRIGGER_MODE_INTERVAL);
                $event->setTriggerInterval($waitDays);
                $event->setTriggerIntervalUnit('d');
            }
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

        foreach ($contacts ?? [$this->contact] as $contact) {
            $member = new CampaignContact();
            $member->setCampaign($campaign);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime());
            $this->em->persist($member);
        }
        $this->em->flush();

        return $campaign;
    }

    private function runCampaign(Campaign $campaign): void
    {
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
    }

    private function moveOnBoard(Deal $deal, string $stage): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', "/s/mautomic/deals/{$deal->getId()}/stage", ['stageId' => $this->stages[$stage]->getId()]);
        $this->assertResponseIsSuccessful();
    }

    private function getStageName(Deal $deal): ?string
    {
        return $this->connection->fetchOne(
            'SELECT s.name FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals d JOIN '.MAUTIC_TABLE_PREFIX.'mautomic_stages s ON s.id = d.stage_id WHERE d.id = ?',
            [$deal->getId()]
        ) ?: null;
    }

    /**
     * @return string[] oldest first
     */
    private function getMoves(Deal $deal): array
    {
        return array_map(
            static fn (DealStageChange $change): string => $change->getFromName().' > '.$change->getToName(),
            $this->em->getRepository(DealStageChange::class)->findBy(['deal' => $deal->getId()], ['id' => 'ASC'])
        );
    }

    /**
     * @return Task[]
     */
    private function getTasks(): array
    {
        return $this->em->getRepository(Task::class)->findBy([], ['id' => 'ASC']);
    }

    private function getReason(Campaign $campaign, string $type): ?string
    {
        // Mautic writes the logs without Doctrine's entity manager
        $this->em->clear();
        foreach ($this->em->getRepository(LeadEventLog::class)->findBy(['campaign' => $campaign->getId()]) as $log) {
            if ($log->getEvent()->getType() === $type) {
                return $log->getMetadata()['reason'] ?? null;
            }
        }

        return null;
    }

    private function countLogs(Campaign $campaign): int
    {
        return $this->em->getRepository(LeadEventLog::class)->count(['campaign' => $campaign->getId()]);
    }
}
