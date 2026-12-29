<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\MenuEvent;
use Mautic\CoreBundle\Menu\MenuHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * What a user may see and change without the permissions for records of others.
 */
class OwnRecordsTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private User $julia;

    private User $admin;

    private Pipeline $pipeline;

    /** @var array<string, Deal> */
    private array $deals;

    /** @var array<string, Task> */
    private array $tasks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin    = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->julia    = $this->createUser('julia', self::OWN + ['mautomic_crm:pipelines' => ['view']]);
        $this->pipeline = $this->createPipeline();

        $this->deals = [
            'assigned' => $this->createDeal('Assigned to Julia', $this->pipeline, 'Lead', $this->julia, '100', 'EUR', $this->admin),
            'created'  => $this->createDeal('Created by Julia', $this->pipeline, 'Lead', null, '20', 'EUR', $this->julia),
            'handed'   => $this->createDeal('Handed over by Julia', $this->pipeline, 'Lead', $this->admin, '3000', 'EUR', $this->julia),
            'other'    => $this->createDeal('Deal of the admin', $this->pipeline, 'Lead', $this->admin, '40000', 'EUR', $this->admin),
        ];
        $this->tasks = [
            'assigned' => $this->createTask('Task for Julia', $this->julia),
            'other'    => $this->createTask('Task of the admin', $this->admin),
        ];
        $this->em->flush();
    }

    public function testListsShowOnlyOwnRecords(): void
    {
        $this->loginAs($this->julia);

        $this->assertEqualsCanonicalizing(['Assigned to Julia', 'Created by Julia'], $this->names('/s/mautomic/deals'));
        $this->assertSame(['Task for Julia'], $this->names('/s/mautomic/tasks'));

        $this->client->request('GET', '/api/mautomic/deals');
        $this->assertResponseIsSuccessful();
        $deals = json_decode((string) $this->client->getResponse()->getContent(), true)['mautomic_deals'];
        $this->assertEqualsCanonicalizing(['Assigned to Julia', 'Created by Julia'], array_column($deals, 'name'));
    }

    public function testPagesOpenOnlyForOwnRecords(): void
    {
        $this->loginAs($this->julia);

        foreach (['view', 'edit'] as $action) {
            $this->assertStatus(200, "/s/mautomic/deals/{$action}/".$this->deals['assigned']->getId());
            $this->assertStatus(200, "/s/mautomic/deals/{$action}/".$this->deals['created']->getId());
            $this->assertStatus(403, "/s/mautomic/deals/{$action}/".$this->deals['handed']->getId());
            $this->assertStatus(403, "/s/mautomic/deals/{$action}/".$this->deals['other']->getId());
            $this->assertStatus(200, "/s/mautomic/tasks/{$action}/".$this->tasks['assigned']->getId());
            $this->assertStatus(403, "/s/mautomic/tasks/{$action}/".$this->tasks['other']->getId());
        }

        // A deal of one's own in the address gives no access to someone else's task
        $this->assertStatus(403, '/s/mautomic/tasks/edit/'.$this->tasks['other']->getId().'?dealId='.$this->deals['assigned']->getId());
        $this->assertStatus(200, '/s/mautomic/tasks/edit/'.$this->tasks['assigned']->getId().'?dealId='.$this->deals['assigned']->getId());
    }

    public function testBoardShowsOnlyOwnDeals(): void
    {
        $this->loginAs($this->julia);

        $board = $this->client->request('GET', '/s/mautomic/pipelines/view/'.$this->pipeline->getId());

        $this->assertResponseIsSuccessful();
        $this->assertEqualsCanonicalizing(
            [(string) $this->deals['assigned']->getId(), (string) $this->deals['created']->getId()],
            $board->filter('.board-deal-card')->each(static fn (Crawler $card): string => (string) $card->attr('data-deal-id'))
        );
        $this->assertStringNotContainsString('40,', $board->filter('.crm-board, #pipeline-board')->text());
    }

    public function testBoardIsEmptyWithoutPermissionForDeals(): void
    {
        $this->loginAs($this->createUser('peter', ['mautomic_crm:pipelines' => ['view']]));

        $board = $this->client->request('GET', '/s/mautomic/pipelines/view/'.$this->pipeline->getId());

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $board->filter('.board-deal-card'));
    }

    public function testCardsOfOthersCantBeMovedWithoutPermission(): void
    {
        $this->loginAs($this->createUser('viewer', [
            'mautomic_crm:pipelines' => ['view'],
            'mautomic_crm:deals'     => ['viewown', 'viewother', 'editown'],
        ]));

        $board = $this->client->request('GET', '/s/mautomic/pipelines/view/'.$this->pipeline->getId());

        $this->assertCount(4, $board->filter('.board-deal-card[draggable="false"]'));
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', '/s/mautomic/deals/'.$this->deals['other']->getId().'/stage', ['stageId' => $this->stage($this->pipeline, 'Won')->getId()]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    public function testDashboardAndForecastCoverOnlyOwnDeals(): void
    {
        $this->loginAs($this->julia);

        $dashboard = $this->client->request('GET', '/s/mautomic/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame('2', $dashboard->filter('#kpi-open-deals .crm-tile__value')->text());
        $this->assertCount(1, $dashboard->filter('#only-own-deals'));
        $this->assertStringNotContainsString('Deal of the admin', $dashboard->filter('.crm-dashboard')->text());

        $this->client->request('GET', '/api/mautomic/forecast');
        $kpis = json_decode((string) $this->client->getResponse()->getContent(), true)['kpis'];
        $this->assertSame(2, $kpis['open_deals_count']);
        $this->assertEquals(120, $kpis['open_deals_value']);
    }

    public function testNotesBelongToTheirAuthor(): void
    {
        $own   = $this->createNote('Mine', $this->deals['assigned'], $this->julia);
        $other = $this->createNote('Of the admin', $this->deals['assigned'], $this->admin);
        $this->em->flush();
        $this->loginAs($this->julia);

        $this->assertStatus(200, '/s/mautomic/notes/edit/'.$own->getId());
        $this->assertStatus(403, '/s/mautomic/notes/edit/'.$other->getId());

        $this->client->request('POST', '/s/mautomic/notes/delete/'.$other->getId());
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/s/mautomic/notes/delete/'.$own->getId());

        $this->em->clear();
        $this->assertCount(1, $this->em->getRepository(Note::class)->findAll());
    }

    public function testTheTimelineOffersOnlyWhatIsAllowed(): void
    {
        $this->createNote('Mine', $this->deals['assigned'], $this->julia);
        $this->createNote('Of the admin', $this->deals['assigned'], $this->admin);
        $reader = $this->createUser('reader', ['mautomic_crm:deals' => ['viewother', 'viewown'], 'mautomic_crm:notes' => ['viewown', 'viewother']]);
        $this->em->flush();
        $url = '/s/mautomic/deals/view/'.$this->deals['assigned']->getId();

        $this->loginAs($this->julia);
        $timeline = $this->client->request('GET', $url)->filter('#deal-timeline');
        $this->assertCount(1, $timeline->filter('a[href*="/notes/new"]'));
        $this->assertCount(1, $timeline->filter('a[href*="/notes/edit/"]'));
        $this->assertCount(1, $timeline->filter('a[href*="/notes/delete/"]'));

        $this->loginAs($reader);
        $timeline = $this->client->request('GET', $url)->filter('#deal-timeline');
        $this->assertCount(1, $timeline);
        $this->assertCount(0, $timeline->filter('a[href*="/notes/"]'));
    }

    public function testMineMeansTheOwner(): void
    {
        $this->loginAs($this->julia);
        $list = $this->client->request('GET', '/s/mautomic/deals?search=is:mine')->text();
        $this->assertStringContainsString('Assigned to Julia', $list);
        $this->assertStringNotContainsString('Created by Julia', $list);

        $this->loginAs($this->admin);
        $list = $this->client->request('GET', '/s/mautomic/deals?search='.urlencode('!is:mine'))->text();
        $this->assertStringContainsString('Assigned to Julia', $list);
        $this->assertStringContainsString('Created by Julia', $list);
        $this->assertStringNotContainsString('Handed over by Julia', $list);

        $list = $this->client->request('GET', '/s/mautomic/tasks?show=all&search=is:mine')->text();
        $this->assertStringContainsString('Task of the admin', $list);
        $this->assertStringNotContainsString('Task for Julia', $list);
    }

    public function testTheMenuShowsTasksToSomebodyWithTasksOnly(): void
    {
        $user = $this->createUser('caller', ['mautomic_crm:tasks' => ['viewown', 'editown']]);
        $this->loginAs($user);

        $this->assertStatus(200, '/s/mautomic/tasks');

        // The page has the menu of whoever opened the first one in this test, so build another
        $event = new MenuEvent(static::getContainer()->get(MenuHelper::class), 'main');
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($event, CoreEvents::BUILD_MENU);
        $this->assertSame(['mautomic_crm.tasks', 'mautomic_crm.task_queues'], array_keys($event->getMenuItems()['children']['mautomic_crm.crm']['children'] ?? []));
    }

    public function testTheMenuOfTasksHasOnlyQueuesThatCanBeChanged(): void
    {
        foreach (['Of Julia' => $this->julia, 'Of the admin' => $this->admin] as $name => $owner) {
            $queue = new TaskQueue();
            $queue->setName($name);
            $queue->setOwner($owner);
            $queue->setCreatedBy($owner);
            $queue->setIsShared(true);
            $queue->setIsPublished(true);
            $this->em->persist($queue);
        }
        $this->em->flush();
        $this->loginAs($this->julia);

        $links = $this->client->request('GET', '/s/mautomic/tasks')->filter('a[href*="batchAddToQueue"]')->each(static fn (Crawler $link): string => trim($link->text()));
        $this->assertSame(['Of Julia'], array_values(array_unique($links)));
    }

    public function testSharedQueuesAreForEveryone(): void
    {
        $queues = [];
        foreach (['Private' => false, 'Shared' => true] as $name => $isShared) {
            $queue = new TaskQueue();
            $queue->setName($name);
            $queue->setOwner($this->admin);
            $queue->setCreatedBy($this->admin);
            $queue->setIsShared($isShared);
            $queue->setIsPublished(true);
            $queue->setDateAdded(new \DateTime());
            $this->em->persist($queue);
            $queues[$name] = $queue;
        }
        $this->em->flush();
        $this->loginAs($this->julia);

        $list = $this->client->request('GET', '/s/mautomic/task-queues');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Shared', $list->text());
        $this->assertStringNotContainsString('Private', $list->text());

        foreach (['view', 'focus'] as $action) {
            $this->assertStatus(200, "/s/mautomic/task-queues/{$action}/".$queues['Shared']->getId());
            $this->assertStatus(403, "/s/mautomic/task-queues/{$action}/".$queues['Private']->getId());
        }
        $this->client->request('POST', '/s/mautomic/task-queues/addTasks/'.$queues['Shared']->getId(), ['taskIds' => [$this->tasks['assigned']->getId()]]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    private function assertStatus(int $expected, string $url): void
    {
        $this->client->request('GET', $url);
        $this->assertSame($expected, $this->client->getResponse()->getStatusCode(), $url);
    }

    /**
     * @return string[]
     */
    private function names(string $url): array
    {
        $list = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        return $list->filter('table tbody td:nth-child(2) a[data-toggle="ajax"]')->each(static fn (Crawler $link): string => trim($link->text()));
    }
}
