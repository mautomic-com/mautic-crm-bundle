<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskQueue;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;

/**
 * Mautic builds the key of the question itself, so a missing text shows up only on the page.
 */
final class DeleteQuestionTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    public function testEveryListAsksInPlainWords(): void
    {
        $pipeline = $this->createPipeline('Thing');
        $this->createDeal('Thing', $pipeline);
        $task = new Task();
        $task->setTitle('Thing');
        $queue = new TaskQueue();
        $queue->setName('Thing');
        $field = new DealField();
        $field->setLabel('Thing');
        $field->setAlias('thing');
        $field->setType('text');
        $reason = new LostReason();
        $reason->setName('Thing');
        $reason->setOrder(1);
        foreach ([$task, $queue, $field, $reason] as $record) {
            $record->setIsPublished(true);
            $this->em->persist($record);
        }
        $this->em->flush();

        foreach ([
            '/s/mautomic/deals'                      => 'Delete the deal, Thing',
            '/s/mautomic/pipelines'                  => 'Delete the pipeline, Thing',
            '/s/mautomic/tasks'                      => 'Delete the task, Thing',
            '/s/mautomic/task-queues'                => 'Delete the task queue, Thing',
            '/s/mautomic-crm/settings/deal-fields'   => 'Delete the custom field, Thing',
            '/s/mautomic-crm/settings/lost-reasons'  => 'Delete the reason, Thing',
        ] as $url => $question) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
            $page = (string) $this->client->getResponse()->getContent();
            $this->assertStringContainsString($question, $page, $url);
            $this->assertStringNotContainsString('.confirmdelete', $page, $url);
        }
    }
}
