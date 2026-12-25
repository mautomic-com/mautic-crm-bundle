<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Command;

use Mautic\CoreBundle\Entity\Notification;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Helper\TaskReminder;
use Symfony\Component\Mime\Email;

final class SendTaskRemindersCommandTest extends MauticMysqlTestCase
{
    private const COMMAND = 'mautomic:tasks:send-reminders';

    protected $useCleanupRollback = true;

    private User $me;

    protected function setUp(): void
    {
        $this->configParams['mailer_from_email'] = 'crm@example.com';
        $this->configParams['mailer_from_name']  = 'CRM';
        parent::setUp();

        $this->me = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->me->setTimezone('Asia/Tokyo');
        $this->em->persist($this->me);
        $this->em->flush();
    }

    public function testOneNotificationAndOneEmailWithALink(): void
    {
        static::getContainer()->get(TaskReminder::class)->setWantsEmail($this->me, true);
        $task = $this->createTask('Call R&D <b>today</b>', '2026-03-15 10:00');

        $output = $this->testSymfonyCommand(self::COMMAND)->getDisplay();
        $this->assertStringContainsString('Sent 1 task reminder', $output);
        // The next run of the cron job has nothing to do
        $this->assertStringContainsString('No task reminders', $this->testSymfonyCommand(self::COMMAND)->getDisplay());

        $notifications = $this->getNotifications();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('Call R&amp;D', (string) $notifications[0]->getHeader());
        $this->assertStringContainsString('2026-03-15 19:00', (string) $notifications[0]->getMessage(), 'In the time zone of the user.');

        $emails = self::getMailerMessages();
        $this->assertCount(1, $emails);
        $email = $emails[0];
        \assert($email instanceof Email);
        $this->assertSame($this->me->getEmail(), $email->getTo()[0]->getAddress());
        $this->assertSame('Task reminder: Call R&D <b>today</b>', $email->getSubject());
        $this->assertStringContainsString('Call R&amp;D &lt;b&gt;today&lt;/b&gt;', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Due 2026-03-15 19:00', (string) $email->getHtmlBody());

        $this->assertSame(1, preg_match('~href="(https?://[^"]+/s/mautomic/tasks/view/'.$task->getId().')"~', (string) $email->getHtmlBody(), $link));
        $this->client->request('GET', $link[1]);
        $this->assertResponseIsSuccessful();
    }

    public function testWithoutThePreferenceThereIsOnlyANotification(): void
    {
        $this->createTask('Call Marta', '2026-03-15 10:00');

        $this->testSymfonyCommand(self::COMMAND);

        $this->assertCount(1, $this->getNotifications());
        $this->assertCount(0, self::getMailerMessages());
    }

    public function testNoReminderForACompletedTaskOrOneNobodyHas(): void
    {
        $this->em->persist($this->createTask('Done', '2026-03-15 10:00')->setStatus('completed'));
        $this->em->persist($this->createTask('Nobody has it', '2026-03-15 10:00')->setOwner(null));
        $this->createTask('Later', '+2 days');
        $this->em->flush();

        $this->assertStringContainsString('No task reminders', $this->testSymfonyCommand(self::COMMAND)->getDisplay());
        $this->assertCount(0, $this->getNotifications());
    }

    /**
     * @return Notification[]
     */
    private function getNotifications(): array
    {
        return $this->em->getRepository(Notification::class)->findBy(['type' => 'mautomic_crm']);
    }

    private function createTask(string $title, string $due): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setIsPublished(true);
        $task->setOwner($this->me);
        $task->setCreatedBy($this->me);
        $task->setDueDate(new \DateTime($due, new \DateTimeZone('UTC')));
        $task->setReminderType('hour_before');
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    public function testATaskAssignedLaterStillHasItsReminder(): void
    {
        $task = $this->createTask('Call Marta', '2026-03-15 10:00');
        $task->setOwner(null);
        $this->em->persist($task);
        $this->em->flush();
        $this->testSymfonyCommand(self::COMMAND);
        $this->assertCount(0, $this->getNotifications());

        $task = $this->em->find(Task::class, $task->getId());
        $task->setOwner($this->em->find(User::class, $this->me->getId()));
        $this->em->persist($task);
        $this->em->flush();
        $this->testSymfonyCommand(self::COMMAND);
        $this->assertCount(1, $this->getNotifications());
    }
}
