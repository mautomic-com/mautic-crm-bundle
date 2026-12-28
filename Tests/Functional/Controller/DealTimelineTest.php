<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\TaskModel;
use Symfony\Component\DomCrawler\Crawler;

class DealTimelineTest extends MauticMysqlTestCase
{
    private Deal $deal;

    /** @var array<string, Stage> */
    private array $stages = [];

    private string $userName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userName = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin'])->getName();

        $pipeline = new Pipeline();
        $pipeline->setName('Sales');
        foreach (['Qualified', 'Proposal', 'Won'] as $order => $name) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setOrder($order);
            $stage->setType('Won' === $name ? 'won' : 'open');
            $pipeline->addStage($stage);
            $this->stages[$name] = $stage;
        }
        $this->em->persist($pipeline);

        $this->deal = new Deal();
        $this->deal->setName('Website rebuild');
        $this->deal->setPipeline($pipeline);
        $this->deal->setStage($this->stages['Qualified']);
        $this->deal->setDateAdded(new \DateTime('-30 days'));
        $this->deal->setCreatedByUser('Adam Wolny');
        $this->em->persist($this->deal);
        $this->em->flush();
    }

    public function testNoteStageChangeAndCompletedTaskAreInOneListNewestFirst(): void
    {
        $this->createNote('Wants to start in March <b>', new \DateTime('-2 days'));
        $task = $this->createTask('Send quote');
        $this->completeTask($task);
        $this->setTime('mautomic_tasks', 'completed_at', '-1 day');
        $this->moveOnTheBoard('Proposal');

        $entries = $this->openDeal()->filter('#deal-timeline article');

        $this->assertSame(['stage', 'task', 'note', 'created'], $entries->extract(['data-type']));
        $this->assertStringContainsString('Moved to Proposal', $entries->eq(0)->text());
        $this->assertStringContainsString('from Qualified · '.$this->userName, $entries->eq(0)->text());
        $this->assertStringContainsString('Task completed: Send quote', $entries->eq(1)->text());
        $this->assertStringContainsString($this->userName, $entries->eq(1)->text());
        $this->assertStringContainsString('Wants to start in March <b>', $entries->eq(2)->text());
        $this->assertStringContainsString('Deal created', $entries->eq(3)->text());
        $this->assertStringContainsString('Adam Wolny', $entries->eq(3)->text());
        $this->assertCount(4, $entries->filter('time[datetime]'));
    }

    public function testTheListCanBeNarrowedToOneType(): void
    {
        $buttons = $this->openDeal()->filter('#deal-timeline [data-timeline-type]');

        $this->assertSame(['', 'email', 'note', 'stage', 'task', 'file'], $buttons->extract(['data-timeline-type']));
        $this->assertSame(['true', 'false', 'false', 'false', 'false', 'false'], $buttons->extract(['aria-pressed']));
    }

    public function testCompletedTasksLeaveTheListOfOpenTasks(): void
    {
        $this->createTask('Call the customer');
        $done = $this->createTask('Send quote');
        $this->completeTask($done);

        $tasks = $this->openDeal()->filter('#deal-tasks')->text();
        $this->assertStringContainsString('Call the customer', $tasks);
        $this->assertStringNotContainsString('Send quote', $tasks);
    }

    public function testReopeningATaskClearsItsCompletionDate(): void
    {
        $task = $this->createTask('Send quote');
        $this->assertNull($task->getCompletedAt());

        $this->completeTask($task);
        $first = $task->getCompletedAt();
        $this->assertNotNull($first);
        $this->assertSame($this->userName, $task->getCompletedByUser());

        $task->setTitle('Send the quote');
        $this->getTaskModel()->saveEntity($task);
        $this->assertSame($first, $task->getCompletedAt(), 'Another change keeps the date.');

        $this->client->request('PATCH', '/api/mautomic/tasks/'.$task->getId().'/edit', ['status' => 'open']);
        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $task = $this->em->find(Task::class, $task->getId());
        $this->assertNull($task->getCompletedAt());
        $this->assertNull($task->getCompletedBy());
        $this->assertNull($task->getCompletedByUser());
        $this->assertSame(['created'], $this->openDeal()->filter('#deal-timeline article')->extract(['data-type']));
    }

    public function testStageChangesFromTheFormAndTheApiAreRecorded(): void
    {
        $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$this->deal->getId())->selectButton('Save')->form();
        $form['deal[stage]']->setValue((string) $this->stages['Proposal']->getId());
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->client->request('PATCH', '/api/mautomic/deals/'.$this->deal->getId().'/edit', ['stage' => $this->stages['Won']->getId()]);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Qualified > Proposal', 'Proposal > Won'], $this->changes());
    }

    public function testOtherChangesAndNewDealsAreNotStageChanges(): void
    {
        $model = static::getContainer()->get(DealModel::class);
        $this->deal->setName('Renamed');
        $model->saveEntity($this->deal);

        $this->deal->setStage($this->stages['Proposal']);
        $this->deal->setStage($this->stages['Qualified']);
        $model->saveEntity($this->deal);

        $new = new Deal();
        $new->setName('New');
        $new->setPipeline($this->deal->getPipeline());
        $new->setStage($this->stages['Proposal']);
        $model->saveEntity($new);

        $this->assertSame([], $this->changes());
    }

    public function testTheHistoryOutlivesTheStageButNotTheDeal(): void
    {
        $this->moveOnTheBoard('Proposal');
        $this->moveOnTheBoard('Won');
        $this->connection->executeStatement('DELETE FROM '.MAUTIC_TABLE_PREFIX.'mautomic_stages WHERE id = '.$this->stages['Proposal']->getId());
        $this->em->clear();

        $this->assertStringContainsString('Moved to Proposal', $this->openDeal()->filter('#deal-timeline')->text());

        $this->connection->executeStatement('DELETE FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals WHERE id = '.$this->deal->getId());
        $this->em->clear();
        $this->assertSame([], $this->changes());
    }

    /**
     * @return string[]
     */
    private function changes(): array
    {
        return array_map(
            static fn (DealStageChange $change): string => $change->getFromName().' > '.$change->getToName(),
            $this->em->getRepository(DealStageChange::class)->findBy([], ['id' => 'ASC'])
        );
    }

    private function moveOnTheBoard(string $stage): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', "/s/mautomic/deals/{$this->deal->getId()}/stage", ['stageId' => $this->stages[$stage]->getId()]);
        $this->assertResponseIsSuccessful();
    }

    private function createNote(string $text, \DateTime $date): void
    {
        $note = new Note();
        $note->setText($text);
        $note->setDeal($this->deal);
        $note->setDateAdded($date);
        $this->em->persist($note);
        $this->em->flush();
    }

    private function createTask(string $title): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setDeal($this->deal);
        $this->getTaskModel()->saveEntity($task);

        return $task;
    }

    private function completeTask(Task $task): void
    {
        $task->setStatus('completed');
        $this->getTaskModel()->saveEntity($task);
    }

    private function getTaskModel(): TaskModel
    {
        return static::getContainer()->get(TaskModel::class);
    }

    private function setTime(string $table, string $column, string $time): void
    {
        $this->connection->executeStatement(
            'UPDATE '.MAUTIC_TABLE_PREFIX."{$table} SET {$column} = ?",
            [(new \DateTime($time, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')]
        );
        $this->em->clear();
    }

    private function openDeal(): Crawler
    {
        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$this->deal->getId());
        $this->assertResponseIsSuccessful();

        return $page;
    }
}
