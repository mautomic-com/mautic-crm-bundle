<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;

/**
 * No note may stay in the database when no page shows it.
 */
final class LostNotesTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    public function testNotesGoWithTheDeal(): void
    {
        $pipeline = $this->createPipeline();
        $contact  = $this->createContact('Jane');
        $one      = $this->createDeal('One', $pipeline);
        $two      = $this->createDeal('Two', $pipeline);
        $three    = $this->createDeal('Three', $pipeline);
        $this->createNote('Only one', $one);
        $this->createNote('One and Jane', $one, null, $contact);
        $this->createNote('Only two', $two);
        $this->createNote('Two and Jane', $two, null, $contact);
        $this->createNote('Only three', $three);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('POST', '/s/mautomic/deals/delete/'.$one->getId());
        $this->assertSame(['One and Jane', 'Only three', 'Only two', 'Two and Jane'], $this->notes());

        $this->client->request('POST', '/s/mautomic/deals/batchDelete?ids='.json_encode([$two->getId()]));
        $this->assertSame(['One and Jane', 'Only three', 'Two and Jane'], $this->notes());
    }

    public function testNotesGoWithTheContact(): void
    {
        $jane = $this->createContact('Jane');
        $adam = $this->createContact('Adam');
        $deal = $this->createDeal('One', $this->createPipeline());
        $this->createNote('Only Jane', null, null, $jane);
        $this->createNote('Jane and one', $deal, null, $jane);
        $this->createNote('Only Adam', null, null, $adam);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('POST', '/s/contacts/delete/'.$jane->getId());
        $this->assertSame(['Jane and one', 'Only Adam'], $this->notes());

        $this->client->request('POST', '/s/contacts/batchDelete?ids='.json_encode([$adam->getId()]));
        $this->assertSame(['Jane and one'], $this->notes());
    }

    public function testTheCommandDeletesNotesLostBefore(): void
    {
        $this->createNote('Lost');
        $this->createNote('Kept', $this->createDeal('One', $this->createPipeline()));
        $this->em->flush();

        // Nothing without a yes
        $this->assertStringContainsString('nothing was deleted', $this->testSymfonyCommand('mautomic:notes:delete-lost')->getDisplay());
        $this->assertSame(['Kept', 'Lost'], $this->notes());

        $this->assertStringContainsString('1 note(s) deleted.', $this->testSymfonyCommand('mautomic:notes:delete-lost', ['--force' => true])->getDisplay());
        $this->assertSame(['Kept'], $this->notes());
        $this->assertStringContainsString('There are no such notes.', $this->testSymfonyCommand('mautomic:notes:delete-lost')->getDisplay());
    }

    /**
     * @return string[]
     */
    private function notes(): array
    {
        return $this->connection->fetchFirstColumn('SELECT text FROM '.MAUTIC_TABLE_PREFIX.'mautomic_notes ORDER BY text');
    }
}
