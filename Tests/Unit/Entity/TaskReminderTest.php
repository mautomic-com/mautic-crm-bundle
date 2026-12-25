<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Entity;

use MauticPlugin\MautomicCrmBundle\Entity\Task;
use PHPUnit\Framework\TestCase;

class TaskReminderTest extends TestCase
{
    public function testDefaultReminderDate(): void
    {
        $task = new Task();
        $this->assertNull($task->getReminderDate());
    }

    public function testDefaultReminderSent(): void
    {
        $task = new Task();
        $this->assertFalse($task->isReminderSent());
    }

    public function testGetSetReminderDate(): void
    {
        $task = new Task();
        $date = new \DateTime('2026-03-15 09:00:00');
        $task->setReminderDate($date);
        $this->assertSame($date, $task->getReminderDate());
    }

    public function testSetReminderDateNull(): void
    {
        $task = new Task();
        $task->setReminderDate(new \DateTime());
        $task->setReminderDate(null);
        $this->assertNull($task->getReminderDate());
    }

    public function testGetSetReminderSent(): void
    {
        $task = new Task();
        $task->setReminderSent(true);
        $this->assertTrue($task->isReminderSent());
    }

    public function testARelativeReminderMovesWithTheDueDate(): void
    {
        $task = new Task();
        $task->setDueDate(new \DateTime('+3 days 12:00'));
        $task->setReminderType('hour_before');
        $this->assertEquals(new \DateTime('+3 days 11:00'), $task->getReminderDate());

        $task->setReminderSent(true);
        $task->setDueDate(new \DateTime('+5 days 15:00'));
        $this->assertEquals(new \DateTime('+5 days 14:00'), $task->getReminderDate());
        $this->assertFalse($task->isReminderSent(), 'There is a new time to remind at.');

        $task->setReminderType('day_before');
        $this->assertEquals(new \DateTime('+4 days 15:00'), $task->getReminderDate());

        $task->setDueDate(null);
        $this->assertNull($task->getReminderDate());
    }

    public function testAReminderThatWouldBeTooLateComesWhenTheTaskIsDue(): void
    {
        $task = new Task();
        $task->setDueDate($due = new \DateTime('+30 minutes'));
        $task->setReminderType('day_before');

        $this->assertEquals($due, $task->getReminderDate());
    }

    public function testADateChosenByHandStaysWhenTheDueDateMoves(): void
    {
        $task = new Task();
        $task->setDueDate(new \DateTime('+3 days'));
        $task->setReminderDate($date = new \DateTime('+1 day'));
        $task->setReminderSent(true);
        $task->setDueDate(new \DateTime('+5 days'));

        $this->assertSame(Task::REMINDER_CUSTOM, $task->getReminderType());
        $this->assertSame($date, $task->getReminderDate());
        $this->assertTrue($task->isReminderSent());

        $task->setReminderType(null);
        $this->assertNull($task->getReminderDate());
    }

    public function testSavingTheSameDueDateChangesNothing(): void
    {
        $task = new Task();
        $task->setReminderType('due');
        $task->snooze($until = new \DateTime('+1 hour'));
        $task->setReminderSent(true);
        $task->setDueDate(clone $until);

        $this->assertTrue($task->isReminderSent());
        $this->assertSame($until, $task->getSnoozedUntil());

        $task->setDueDate(new \DateTime('+2 hours'));
        $this->assertNull($task->getSnoozedUntil(), 'A new due date ends the snooze.');
    }

    public function testACopyOfATaskIsRemindedOfAgain(): void
    {
        $task = new Task();
        $task->snooze(new \DateTime('+1 day'));
        $task->setReminderType('due');
        $task->setReminderSent(true);
        $copy = clone $task;

        $this->assertFalse($copy->isReminderSent());
        $this->assertNull($copy->getSnoozedUntil());
    }
}
