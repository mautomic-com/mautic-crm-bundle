<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DashboardBundle\Entity\Widget;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\MautomicCrmBundle\Controller\TaskQueueController;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\EventListener\DashboardSubscriber;
use MauticPlugin\MautomicCrmBundle\Helper\MyTasks;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class MyTasksTest extends MauticMysqlTestCase
{
    private User $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
    }

    public function testQueuesAndWidgetSortTasksByDay(): void
    {
        $this->createTask('Yesterday late', '-1 day 23:59');
        $this->createTask('Today at midnight', 'today 00:00');
        $this->createTask('Today late', 'today 23:59');
        $this->createTask('Tomorrow', '+1 day 00:00');
        $this->createTask('In a week', '+7 days 23:59');
        $this->createTask('Later', '+8 days 00:00');
        $this->createTask('No date', null);
        $this->createTask('Done today', 'today 12:00')->setStatus('completed');
        $this->em->flush();

        $this->assertSame(['Yesterday late'], $this->titlesIn(MyTasks::OVERDUE));
        $this->assertSame(['Today at midnight', 'Today late'], $this->titlesIn(MyTasks::TODAY));

        $widget = $this->openWidget();
        $this->assertSame(['1', '2', '2'], $widget->filter('.crm-my-tasks__count strong')->each(static fn (Crawler $count): string => $count->text()));
        $this->assertSame(
            ['Yesterday late', 'Today at midnight', 'Today late', 'Tomorrow', 'In a week'],
            $widget->filter('.crm-my-tasks__list li > :first-child')->each(static fn (Crawler $row): string => $row->text())
        );
        $this->assertSame('Overdue', $widget->filter('.crm-my-tasks__list .label')->first()->text());
        $this->assertStringContainsString("Start today's queue", $widget->text());
    }

    public function testACompletedTaskLeavesTheQueueAndTheWidget(): void
    {
        $task = $this->createTask('Call Marta', 'today 11:00');
        $this->createTask('Prepare the offer', 'today 15:00');
        $this->em->flush();
        $this->assertStringContainsString('Call Marta', $this->openWidget()->text());

        $crawler = $this->client->request('GET', '/s/mautomic/task-queues/focus/today?start=1');
        $this->assertStringContainsString('Call Marta', $crawler->filter('#focusCard')->text());
        $crawler = $this->client->submit($crawler->filter('#focusCard button[value="completed"]')->form());
        $this->assertStringContainsString('Prepare the offer', $crawler->filter('#focusCard')->text());
        $this->assertStringContainsString('1/2', $crawler->filter('#focusProgressBar')->text());

        $this->em->clear();
        $this->assertSame('completed', $this->em->find(Task::class, $task->getId())->getStatus());
        $this->assertSame(['Prepare the offer'], $this->titlesIn(MyTasks::TODAY));
        $this->assertStringNotContainsString('Call Marta', $this->openWidget()->text());
    }

    public function testASkippedTaskComesBackWithTheNextStart(): void
    {
        $task = $this->createTask('Call Marta', 'today 11:00');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/s/mautomic/task-queues/focus/today?start=1');
        $this->client->submit($crawler->filter('#focusCard button[value="skipped"]')->form());
        $this->assertStringContainsString('All tasks processed', (string) $this->client->getResponse()->getContent());

        // Going back to the page doesn't start again, the button does
        $this->assertCount(0, $this->client->request('GET', '/s/mautomic/task-queues/focus/today')->filter('#focusCard'));
        $this->assertCount(1, $this->client->request('GET', '/s/mautomic/task-queues/focus/today?start=1')->filter('#focusCard'));

        $this->em->clear();
        $this->assertSame('open', $this->em->find(Task::class, $task->getId())->getStatus());
    }

    public function testNobodySeesOrCompletesTheTasksOfAnotherUser(): void
    {
        $julia = $this->createUser(['viewown', 'editown']);
        $mine  = $this->createTask('Task of the admin', 'today 11:00');
        $this->createTask('Task given to Julia', 'today 12:00', $julia);
        $this->createTask('Nobody\'s task', 'today 13:00')->setOwner(null);
        $this->em->flush();
        $this->assertSame(['Task of the admin'], $this->titlesIn(MyTasks::TODAY));

        $this->switchUser($julia);
        $this->assertSame(['Task given to Julia'], $this->titlesIn(MyTasks::TODAY));
        $widget = $this->openWidget();
        $this->assertStringContainsString('Task given to Julia', $widget->text());
        $this->assertStringNotContainsString('Task of the admin', $widget->text());
        // Someone else created it and Julia may open only tasks she created, so there is no link to a refused page
        $this->assertCount(0, $widget->filter('.crm-my-tasks__list a'));

        $this->client->request('POST', '/s/mautomic/task-queues/focusUpdate/today', ['itemId' => $mine->getId(), 'action' => 'completed']);
        $this->em->clear();
        $this->assertSame('open', $this->em->find(Task::class, $mine->getId())->getStatus());
    }

    public function testWithoutEditPermissionTasksCanOnlyBeRead(): void
    {
        $julia = $this->createUser(['viewown']);
        $task  = $this->createTask('Task given to Julia', 'today 12:00', $julia);
        $this->em->flush();
        $this->switchUser($julia);

        $crawler = $this->client->request('GET', '/s/mautomic/task-queues/focus/today?start=1');
        $this->assertStringContainsString('Task given to Julia', $crawler->filter('#focusCard')->text());
        $this->assertCount(0, $crawler->filter('#focusCard button'));

        $this->client->request('POST', '/s/mautomic/task-queues/focusUpdate/today', ['itemId' => $task->getId(), 'action' => 'completed']);
        $this->em->clear();
        $this->assertSame('open', $this->em->find(Task::class, $task->getId())->getStatus());
    }

    public function testWithoutAccessToTasksThereIsNoQueue(): void
    {
        $julia = $this->createUser([]);
        $this->createTask('Task given to Julia', 'today 12:00', $julia);
        $this->em->flush();
        $this->switchUser($julia);

        foreach (['view', 'focus'] as $action) {
            $this->client->request('GET', '/s/mautomic/task-queues/'.$action.'/today');
            $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        }
        $this->assertStringNotContainsString('Task given to Julia', $this->openWidget()->text());
    }

    public function testTodayFollowsTheTimeZoneOfTheUser(): void
    {
        // At any time of day one of these places has another date than UTC
        [$timezone, $time] = (int) gmdate('G') >= 10 ? ['Pacific/Kiritimati', '23:00'] : ['Pacific/Pago_Pago', '01:00'];
        $this->me->setTimezone($timezone);
        $this->em->persist($this->me);
        $due = new \DateTime('today '.$time, new \DateTimeZone($timezone));
        $this->assertNotSame(gmdate('Y-m-d'), (clone $due)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));

        $task = $this->createTask('My evening or morning', null);
        $task->setDueDate($due);
        $this->em->flush();

        $this->assertSame(['My evening or morning'], $this->titlesIn(MyTasks::TODAY));
        $this->assertSame([], $this->titlesIn(MyTasks::OVERDUE));
    }

    public function testTheListOfQueuesShowsBothWithTheirNumbers(): void
    {
        $this->createTask('Yesterday', '-1 day 12:00');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/s/mautomic/task-queues');

        $this->assertResponseIsSuccessful();
        $queues = $crawler->filter('#my-task-queues .panel');
        $this->assertStringContainsString('Today 0', $queues->eq(0)->text());
        $this->assertStringContainsString('Overdue 1', $queues->eq(1)->text());
        $this->assertCount(1, $queues->filter('.btn'), 'An empty queue has nothing to start.');
        $this->assertGreaterThan(0, $crawler->filter('nav a[href="/s/mautomic/task-queues"]')->count(), 'The menu has an item for the queues.');
    }

    /**
     * @return string[]
     */
    private function titlesIn(string $queue): array
    {
        $crawler = $this->client->request('GET', '/s/mautomic/task-queues/view/'.$queue);
        $this->assertResponseIsSuccessful();

        return $crawler->filter('#my-queue tbody tr')->each(static fn (Crawler $row): string => $row->filter('td')->first()->text());
    }

    private function openWidget(): Crawler
    {
        $user = static::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();
        $user = $user instanceof User ? $user : $this->me;

        $widget = $this->em->getRepository(Widget::class)->findOneBy(['type' => DashboardSubscriber::WIDGET, 'createdBy' => $user->getId()]);
        if (null === $widget) {
            $widget = new Widget();
            $widget->setName('My tasks');
            $widget->setType(DashboardSubscriber::WIDGET);
            $widget->setWidth(50);
            $widget->setHeight(445);
            $widget->setCreatedBy($user);
            $this->em->persist($widget);
            $this->em->flush();
        }

        $this->client->xmlHttpRequest('GET', '/s/dashboard/widget/'.$widget->getId());
        $this->assertResponseIsSuccessful();

        return new Crawler(json_decode((string) $this->client->getResponse()->getContent(), true)['widgetHtml']);
    }

    private function createTask(string $title, ?string $due, ?User $owner = null): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setIsPublished(true);
        $task->setOwner($owner ?? $this->me);
        $task->setCreatedBy($this->me);
        if (null !== $due) {
            $task->setDueDate(new \DateTime($due));
        }
        $this->em->persist($task);

        return $task;
    }

    /**
     * @param string[] $permissions
     */
    private function createUser(array $permissions): User
    {
        $role = new Role();
        $role->setName('Limited');
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName('Julia');
        $user->setLastName('Brandt');
        $user->setUsername('julia');
        $user->setEmail('julia@example.com');
        $user->setPassword('unused-in-this-test');
        $user->setRole($role);
        $this->em->persist($user);

        if ([] !== $permissions) {
            static::getContainer()->get(RoleModel::class)->setRolePermissions($role, ['mautomic_crm:tasks' => $permissions]);
        }
        $this->em->flush();

        return $user;
    }

    private function switchUser(User $user): void
    {
        $this->logoutUser();
        $user = $this->em->find(User::class, $user->getId());
        $this->loginUser($user);

        // Unlike in a real request, services live on in the test and would remember the previous user
        $container = static::getContainer();
        (new \ReflectionProperty(CorePermissions::class, 'grantedPermissions'))->setValue($container->get(CorePermissions::class), []);
        (new \ReflectionProperty(CommonController::class, 'user'))->setValue($container->get(TaskQueueController::class), $user);
    }
}
