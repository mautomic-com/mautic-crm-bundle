<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueueItem;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The tabs of the task list, the tick that completes a task, and the order of a queue.
 */
class TaskListTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private User $admin;

    private User $julia;

    /** @var array<string, Task> */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->julia = $this->createUser('julia', self::OWN);
        foreach (['Without a date' => null, 'Next week' => '+7 days', 'Yesterday' => '-1 day'] as $title => $due) {
            $this->tasks[$title] = $this->createTask($title, $this->admin)->setDueDate(null === $due ? null : new \DateTime($due));
        }
        $this->tasks['Done']  = $this->createTask('Done', $this->admin)->setStatus('completed');
        $this->tasks['Julia'] = $this->createTask('Julia', $this->julia)->setDueDate(new \DateTime('+1 day'));
        $this->em->flush();
    }

    public function testTabs(): void
    {
        $this->assertSame(['Yesterday', 'Julia', 'Next week', 'Without a date'], $this->titles('/s/mautomic/tasks'));
        $this->assertSame(['Yesterday', 'Next week', 'Without a date'], $this->titles('/s/mautomic/tasks?show=mine'));
        $this->assertSame(['Yesterday'], $this->titles('/s/mautomic/tasks?show=overdue'));
        $this->assertSame(['Done'], $this->titles('/s/mautomic/tasks?show=completed'));
        $this->assertCount(4, $this->titles('/s/mautomic/tasks?show=nonsense'));

        $this->loginAs($this->julia);
        $this->assertSame(['Julia'], $this->titles('/s/mautomic/tasks'));
    }

    public function testTheTickCompletesAndOpensAgain(): void
    {
        $page = $this->client->request('GET', '/s/mautomic/tasks');
        $this->client->submit($this->tick($page, 'Yesterday')->form(), [], ['HTTP_REFERER' => $page->getUri()]);
        $this->assertStringContainsString('Completed: Yesterday', (string) $this->client->getResponse()->getContent());
        $this->assertStringEndsWith('/s/mautomic/tasks', $this->client->getRequest()->getUri());
        $task = $this->reload('Yesterday');
        $this->assertSame([true, 'admin'], [$task->isCompleted(), $this->em->find(User::class, $task->getCompletedBy())?->getUserIdentifier()]);

        $page = $this->client->request('GET', '/s/mautomic/tasks?show=completed');
        $this->client->submit($this->tick($page, 'Yesterday')->form());
        $this->assertFalse($this->reload('Yesterday')->isCompleted());

        $url = '/s/mautomic/tasks/'.$this->tasks['Yesterday']->getId().'/complete';
        $this->client->request('POST', $url, ['status' => 'completed', '_token' => 'wrong'], [], ['HTTP_REFERER' => 'https://example.com/s/']);
        $this->assertFalse($this->reload('Yesterday')->isCompleted());
        $this->assertStringEndsWith('/s/mautomic/tasks', $this->client->getRequest()->getUri());

        $this->loginAs($this->julia);
        $this->client->request('POST', $url, ['status' => 'completed']);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testAQueueGoesInItsOrderWithoutCompletedAndForeignTasks(): void
    {
        $queue = new TaskQueue();
        $queue->setName('Calls');
        $queue->setIsPublished(true);
        $queue->setOwner($this->julia);
        $this->em->persist($queue);
        $this->tasks['Julia 2'] = $this->createTask('Julia 2', $this->julia)->setDueDate(new \DateTime('today'));
        $this->tasks['Julia 3'] = $this->createTask('Julia 3', $this->julia)->setPriority('urgent');
        $this->em->flush();

        $this->loginAs($this->julia);
        $ids = array_map(fn (string $title): ?int => $this->tasks[$title]->getId(), ['Julia', 'Julia 2', 'Julia 3', 'Yesterday', 'Julia']);
        $this->client->request('POST', '/s/mautomic/tasks/batchAddToQueue?queueId='.$queue->getId().'&ids='.json_encode($ids));
        $this->assertStringContainsString('3 task(s) added to queue', (string) $this->client->getResponse()->getContent());
        $this->assertCount(3, $this->em->getRepository(TaskQueueItem::class)->findAll());

        $focus = '/s/mautomic/task-queues/focus/'.$queue->getId();
        $this->assertStringContainsString('Julia 2', $this->client->request('GET', $focus)->filter('#focusCard')->text());

        $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.'mautomic_task_queues', ['sort_order' => 'priority'], ['id' => $queue->getId()]);
        $this->em->clear();
        $this->assertStringContainsString('Julia 3', $this->client->request('GET', $focus)->filter('#focusCard')->text());

        $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.'mautomic_tasks', ['status' => 'completed'], ['id' => $this->tasks['Julia 3']->getId()]);
        $this->em->clear();
        $page = $this->client->request('GET', $focus);
        $this->assertStringContainsString('Julia 2', $page->filter('#focusCard')->text());
        $this->assertStringContainsString('1/3', $page->filter('#focusProgressBar')->text());
    }

    public function testTheDealPageHidesTasksAndNotesOfOthers(): void
    {
        $deal = $this->createDeal('Website', $this->createPipeline(), 'Lead', $this->julia);
        $this->createTask('Hers', $this->julia, $deal);
        $this->createTask('Of the admin', $this->admin, $deal);
        $this->createTask('Completed by the admin', $this->admin, $deal)->setStatus('completed');
        $this->createNote('Secret of the admin', $deal, $this->admin);
        $this->em->flush();

        $this->loginAs($this->julia);
        $html = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId())->html();
        $this->assertStringContainsString('Hers', $html);
        foreach (['Of the admin', 'Completed by the admin', 'Secret of the admin'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    /**
     * @return string[]
     */
    private function titles(string $url): array
    {
        $page = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        return $page->filter('a[href*="/s/mautomic/tasks/view/"]')->each(static fn (Crawler $link): string => trim($link->text()));
    }

    private function tick(Crawler $page, string $title): Crawler
    {
        return $page->filter('form.crm-task-tick[action$="/'.$this->tasks[$title]->getId().'/complete"]');
    }

    private function reload(string $title): Task
    {
        $this->em->clear();

        return $this->em->find(Task::class, $this->tasks[$title]->getId()) ?? throw new \LogicException($title);
    }
}
