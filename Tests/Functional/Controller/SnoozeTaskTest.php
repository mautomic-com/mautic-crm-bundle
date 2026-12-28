<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueueItem;
use MauticPlugin\MautomicCrmBundle\Helper\TaskReminder;
use Symfony\Component\DomCrawler\Crawler;

final class SnoozeTaskTest extends MauticMysqlTestCase
{
    private const TODAY = '/s/mautomic/task-queues/focus/today';

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
    }

    public function testATaskSnoozedUntilTomorrowLeavesToday(): void
    {
        $task = $this->createTask('Call Marta', 'today 23:58');
        $this->createTask('Prepare the offer', 'today 23:59');
        $task->setReminderType('hour_before');
        $this->em->persist($task);
        $this->em->flush();

        $crawler = $this->client->request('GET', self::TODAY.'?start=1');
        $crawler = $this->client->submit($crawler->filter('#snooze button[value="tomorrow"]')->form());

        $this->assertStringContainsString('Prepare the offer', $crawler->filter('#focusCard')->text());
        $this->assertStringContainsString('1/2', $crawler->filter('#focusProgressBar')->text());
        $this->assertStringContainsString('1 snoozed', $crawler->text());

        $task = $this->reload($task);
        $this->assertEquals(new \DateTime('tomorrow 09:00'), $task->getDueDate());
        $this->assertEquals(new \DateTime('tomorrow 08:00'), $task->getReminderDate(), 'The reminder moves with the task.');
        $this->assertSame('open', $task->getStatus());
    }

    public function testTheLabelOfAnUrgentTaskStandsOutMost(): void
    {
        $task = $this->createTask('Call Marta', 'today 23:59');

        foreach (['urgent' => 'danger', 'high' => 'warning', 'normal' => 'info', 'low' => 'default'] as $priority => $color) {
            $task->setPriority($priority);
            $this->em->persist($task);
            $this->em->flush();
            $label = $this->client->request('GET', self::TODAY.'?start=1')->filter('#focusCard .panel-heading .label');
            $this->assertSame('label label-'.$color, $label->attr('class'), $priority);
        }
    }

    public function testATaskSnoozedForAnHourComesBackAfterIt(): void
    {
        $task = $this->createTask('Call Marta', 'today 23:59');

        $crawler = $this->client->request('GET', self::TODAY.'?start=1');
        $this->client->submit($crawler->filter('#snooze button[value="hour"]')->form());
        $this->assertCount(0, $this->client->request('GET', self::TODAY)->filter('#focusCard'));
        $this->assertCount(0, $this->client->request('GET', self::TODAY.'?start=1')->filter('#focusCard'), 'Start doesn\'t wake it up.');

        $task = $this->reload($task);
        $this->assertEqualsWithDelta(time() + 3600, $task->getDueDate()?->getTimestamp(), 61);

        // An hour later; the start of today keeps the test independent of the time of day
        $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.'mautomic_tasks', ['due_date' => $this->utc('today 00:00'), 'snoozed_until' => $this->utc('today 00:00')], ['id' => $task->getId()]);
        $this->em->clear();
        $crawler = $this->client->request('GET', self::TODAY);
        $this->assertStringContainsString('Call Marta', $crawler->filter('#focusCard')->text());
        $this->assertStringContainsString('0/1', $crawler->filter('#focusProgressBar')->text());
    }

    public function testAChosenDateMustBeInTheFuture(): void
    {
        $task = $this->createTask('Call Marta', 'today 23:59');

        foreach (['2020-01-01T10:00', 'not a date', ''] as $date) {
            $this->snoozeUntil($date);
            $this->assertStringContainsString('Choose a time in the future', (string) $this->client->getResponse()->getContent());
            $this->assertEquals(new \DateTime('today 23:59'), $this->reload($task)->getDueDate());
        }

        $this->snoozeUntil((new \DateTime('+10 days'))->format('Y-m-d').'T14:30');
        $this->assertEquals(new \DateTime('+10 days 14:30'), $this->reload($task)->getDueDate());
    }

    public function testASavedQueueWaitsForASnoozedTask(): void
    {
        $queue = new TaskQueue();
        $queue->setName('Calls');
        $queue->setSortOrder('created');
        $queue->setIsPublished(true);
        $this->em->persist($queue);
        foreach (['Call Marta', 'Call Jan'] as $order => $title) {
            $item = new TaskQueueItem();
            $item->setQueue($queue);
            $item->setTask($this->createTask($title, 'today 23:59'));
            $item->setItemOrder($order);
            $item->setStatus('pending');
            $this->em->persist($item);
        }
        $this->em->flush();
        $url = '/s/mautomic/task-queues/focus/'.$queue->getId();

        $crawler = $this->client->submit($this->client->request('GET', $url)->filter('#snooze button[value="week"]')->form());
        $this->assertStringContainsString('Call Jan', $crawler->filter('#focusCard')->text());
        $this->assertStringContainsString('1 snoozed', $crawler->text());
        $this->assertStringContainsString('1 remaining', $crawler->text());

        $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.'mautomic_tasks', ['snoozed_until' => '2020-01-01 00:00:00'], ['title' => 'Call Marta']);
        $this->em->clear();
        $this->assertStringContainsString('Call Marta', $this->client->request('GET', $url)->filter('#focusCard')->text());
    }

    public function testTheReminderIsChosenInFocusMode(): void
    {
        $task = $this->createTask('Call Marta', 'today 23:59');
        $task->setDueDate(new \DateTime('today 00:00'));
        $this->em->persist($task);
        $this->em->flush();

        $form = $this->client->request('GET', self::TODAY.'?start=1')->filter('#focus-reminder')->form();
        $form['reminderType']->setValue('due');
        $crawler = $this->client->submit($form);
        $this->assertStringContainsString('Call Marta', $crawler->filter('#focusCard')->text(), 'The task stays on the screen.');
        $this->assertSame('due', $crawler->filter('#focus-reminder-type option[selected]')->attr('value'));
        $this->assertEquals(new \DateTime('today 00:00'), $this->reload($task)->getReminderDate());

        $form = $crawler->filter('#focus-reminder')->form();
        $form['reminderType']->setValue('custom');
        $form['reminderDate']->setValue('2030-05-06T07:08');
        $crawler = $this->client->submit($form);
        $this->assertEquals(new \DateTime('2030-05-06 07:08'), $this->reload($task)->getReminderDate());

        $form = $crawler->filter('#focus-reminder')->form();
        $form['reminderType']->setValue('');
        $this->client->submit($form);
        $this->assertNull($this->reload($task)->getReminderDate());
    }

    public function testEveryoneTurnsEmailsOnForThemselves(): void
    {
        $this->createTask('Call Marta', 'today 23:59');
        $reminder = static::getContainer()->get(TaskReminder::class);
        $this->assertFalse($reminder->wantsEmail($this->me));

        $form = $this->client->request('GET', '/s/mautomic/task-queues')->filter('form.reminder-email')->form();
        $crawler = $this->client->submit($form, ['wantsEmail' => '1']);
        $this->assertCount(1, $crawler->filter('form.reminder-email input[checked]'));

        // The same setting is on the card of one's own task
        $form = $this->client->request('GET', self::TODAY.'?start=1')->filter('form.reminder-email')->form();
        $crawler = $this->client->submit($form, ['wantsEmail' => false]);
        $this->assertStringContainsString('Call Marta', $crawler->filter('#focusCard')->text());
        $this->assertCount(0, $crawler->filter('form.reminder-email input[checked]'));
    }

    public function testTheTaskFormKeepsTheRuleOfTheReminder(): void
    {
        $crawler = $this->client->request('GET', '/s/mautomic/tasks/new');
        $form    = $crawler->selectButton('task[buttons][apply]')->form();
        $form['task[title]']->setValue('Call Marta');
        $form['task[reminderType]']->setValue('hour_before');
        $crawler = $this->client->submit($form);
        $this->assertStringContainsString('Enter a due date first', $crawler->text());

        $form = $crawler->selectButton('task[buttons][apply]')->form();
        $form['task[reminderType]']->setValue('custom');
        $crawler = $this->client->submit($form);
        $this->assertStringContainsString('Choose the date of the reminder', $crawler->text());

        $form = $crawler->selectButton('task[buttons][apply]')->form();
        $form['task[dueDate]']->setValue('2030-05-06T10:00');
        $form['task[reminderType]']->setValue('hour_before');
        $form['task[reminderDate]']->setValue('2029-01-01T00:00');
        $crawler = $this->client->submit($form);
        $task    = $this->em->getRepository(Task::class)->findOneBy(['title' => 'Call Marta']);
        $this->assertEquals(new \DateTime('2030-05-06 09:00'), $task->getReminderDate());

        $form = $this->client->request('GET', '/s/mautomic/tasks/edit/'.$task->getId())->selectButton('task[buttons][apply]')->form();
        $form['task[dueDate]']->setValue('2030-05-07T12:00');
        $this->client->submit($form);
        $this->assertEquals(new \DateTime('2030-05-07 11:00'), $this->reload($task)->getReminderDate());
    }

    public function testTheApiTakesADateWithoutAType(): void
    {
        $this->client->request('POST', '/api/mautomic/tasks/new', ['title' => 'From the API', 'dueDate' => '2030-05-06 10:00', 'reminderDate' => '2030-05-05 08:00']);
        $task = $this->apiTask();
        $this->assertSame('custom', $task['reminderType']);
        $this->assertStringStartsWith('2030-05-05T08:00', $task['reminderDate']);

        $this->client->request('PATCH', '/api/mautomic/tasks/'.$task['id'].'/edit', ['reminderType' => 'day_before']);
        $this->assertStringStartsWith('2030-05-05T10:00', $this->apiTask()['reminderDate']);

        $this->client->request('PATCH', '/api/mautomic/tasks/'.$task['id'].'/edit', ['dueDate' => '2030-06-06 10:00']);
        $this->assertStringStartsWith('2030-06-05T10:00', $this->apiTask()['reminderDate']);

        $all = ['title' => 'From the API', 'status' => 'open', 'priority' => 'normal', 'dueDate' => '2030-06-06 10:00'];
        foreach (['PATCH', 'PUT'] as $method) {
            $this->client->request($method, '/api/mautomic/tasks/'.$task['id'].'/edit', ['reminderDate' => '2030-01-02 03:00'] + $all);
            $this->assertStringStartsWith('2030-01-02T03:00', $this->apiTask()['reminderDate']);
            $this->client->request($method, '/api/mautomic/tasks/'.$task['id'].'/edit', ['reminderDate' => ''] + $all);
            $this->assertNull($this->apiTask()['reminderType']);
            $this->client->request($method, '/api/mautomic/tasks/'.$task['id'].'/edit', ['reminderType' => 'due'] + $all);
            $this->assertStringStartsWith('2030-06-06T10:00', $this->apiTask()['reminderDate']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function apiTask(): array
    {
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['task'];
    }

    private function snoozeUntil(string $date): Crawler
    {
        $form = $this->client->request('GET', self::TODAY.'?start=1')->filter('#snooze-date button')->form();
        $form['snoozeDate']->setValue($date);

        return $this->client->submit($form);
    }

    private function utc(string $time): string
    {
        return (new \DateTime($time))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function reload(Task $task): Task
    {
        $this->em->clear();

        return $this->em->find(Task::class, $task->getId());
    }

    private function createTask(string $title, string $due): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setIsPublished(true);
        $task->setOwner($this->me);
        $task->setCreatedBy($this->me);
        $task->setDueDate(new \DateTime($due));
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }
}
