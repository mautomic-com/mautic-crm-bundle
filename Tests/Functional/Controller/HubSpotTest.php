<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\ImportTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;

class HubSpotTest extends MauticMysqlTestCase
{
    use ImportTrait;
    use RecordsTrait;
    use UsersTrait;

    private const DEALS = <<<'CSV'
        Record ID,Deal Name,Deal Stage,Deal owner,Associated Contact
        101,Website,Proposal,Anna Test,Jane Doe (jane@acme.example)
        102,Shop,Lead,Old Colleague,
        CSV;

    private const TASKS = <<<'CSV'
        Record ID,Task Title,Associated Deal IDs,Due Date,Task Status,Priority,Assigned to,Notes
        501,Call Jane,101,2027-01-05 09:30,Not started,High,Anna Test,<p>About the <b>price</b></p>
        502,Send the offer,102,2026-02-01 12:00,Completed,None,Old Colleague,
        503,Lost task,999,2027-01-05 09:30,Not started,Low,,
        CSV;

    private const NOTES = <<<'CSV'
        Record ID,Note Body,Activity Date,Activity created by,Associated Deal IDs
        901,"<p>They want it &amp; soon</p><p>Second line</p>",2025-03-04 10:15,Anna Test,101
        902,From before,2024-11-30 08:00,Old Colleague,102
        903,About both,2025-05-05 08:00,Anna Test,101
        903,About both,2025-05-05 08:00,Anna Test,102
        904,Nowhere to go,2025-05-05 08:00,Anna Test,999
        CSV;

    protected function setUp(): void
    {
        $this->setUpImport();
        parent::setUp();

        $this->createPipeline();
        $this->createUser('anna', self::OWN);
    }

    protected function beforeTearDown(): void
    {
        $this->removeImportFolder();
    }

    public function testTheWholeMove(): void
    {
        $page = $this->wizard();
        $this->assertCount(4, $page->filter('[data-step]'));
        $this->assertStringContainsString('appear here after the first step', $page->filter('[data-step=people]')->text());

        $page = $this->import($this->upload(self::DEALS, 'deals', true));
        $this->assertStringContainsString('Next step', $page->filter('#import-result')->text());
        $page = $this->wizard();
        $this->assertStringContainsString('2 imported', $page->filter('[data-step=deals]')->text());
        $this->assertSame('Done', $page->filter('[data-step=deals] .label')->text());
        $this->assertStringContainsString('1 HubSpot user matched, 1 not matched', $page->filter('[data-step=people]')->text());
        $this->assertSame('Check', $page->filter('[data-step=people] .label')->text());

        $page = $this->upload(self::TASKS, 'tasks', true);
        $this->assertSame(['2', '0', '1'], $this->counts($page));
        $this->assertStringContainsString('1 task belongs to a deal that is not in Mautic.', $page->filter('#import-without-deal')->text());
        $this->import($page);
        $this->em->clear();
        $tasks = $this->em->getRepository(Task::class)->findBy([], ['id' => 'ASC']);
        $this->assertCount(2, $tasks);
        $this->assertSame('Website', $tasks[0]->getDeal()?->getName());
        $this->assertSame('About the price', $tasks[0]->getDescription());
        $this->assertSame('high', $tasks[0]->getPriority());
        $this->assertSame('anna', $tasks[0]->getOwner()?->getUserIdentifier());
        $this->assertSame('2027-01-05', $tasks[0]->getDueDate()?->format('Y-m-d'));
        $this->assertTrue($tasks[1]->isCompleted());
        $this->assertSame('2026-02-01', $tasks[1]->getCompletedAt()?->format('Y-m-d'));

        $page = $this->import($this->upload(self::NOTES, 'notes', true));
        $this->assertSame(['4', '0', '1'], $this->counts($page));
        $this->assertStringContainsString('904,"Nowhere to go"', $this->download($page->filter('#import-skipped')->attr('href')));
        $this->em->clear();
        $notes = $this->em->getRepository(Note::class)->findBy([], ['id' => 'ASC']);
        $this->assertSame(['Website', 'Shop', 'Website', 'Shop'], array_map(static fn (Note $note): ?string => $note->getDeal()?->getName(), $notes));
        $this->assertSame("They want it & soon\nSecond line", $notes[0]->getText());
        $this->assertSame('Anna Test', $notes[0]->getCreatedByUser());
        $this->assertSame('2025-03-04', $notes[0]->getDateAdded()?->format('Y-m-d'));
        $this->assertSame('Old Colleague', $notes[1]->getCreatedByUser());
        $this->assertNull($notes[1]->getCreatedBy());
        $this->assertSame('2024-11-30', $notes[1]->getDateAdded()?->format('Y-m-d'));

        $page = $this->wizard();
        $this->assertStringContainsString('4 imported, 1 row skipped', $page->filter('[data-step=notes]')->text());
        $this->assertSame('Check', $page->filter('[data-step=notes] .label')->text());

        // Everything again: nothing is created twice
        foreach ([['deals', self::DEALS, 2], ['tasks', self::TASKS, 2], ['notes', self::NOTES, 4]] as [$type, $file, $count]) {
            $page = $this->import($this->upload($file, $type, true));
            $this->assertSame(['0', (string) $count], array_slice($this->counts($page), 0, 2), $type);
        }
        $this->assertStringContainsString('4 imported', $this->wizard()->filter('[data-step=notes]')->text());
    }

    public function testPeopleAreMatchedForTheNextFiles(): void
    {
        $this->import($this->upload(self::DEALS, 'deals', true));
        $form = $this->wizard()->filter('#hubspot-people')->form();
        $this->assertSame('Old Colleague', $form['people[2][name]']->getValue());
        $form->setValues(['people[2][id]' => '1']);
        $page = $this->client->submit($form);
        $this->assertStringContainsString('2 HubSpot users matched', $page->filter('[data-step=people]')->text());

        $this->import($this->upload(self::DEALS, 'deals', true));
        $this->assertSame('admin', $this->deals()['Shop']->getOwner()?->getUserIdentifier());
    }

    /**
     * Columns of an export with all properties, sorted by name as in HubSpot.
     */
    public function testNotesKeepTheirWholeText(): void
    {
        $this->import($this->upload(self::DEALS, 'deals', true));
        $page = $this->import($this->upload(<<<'CSV'
            Record ID,Activity assigned to,Activity created by,Activity date,Body preview,Create date,Created by user ID,Note body,Associated Deal,Associated Deal IDs
            901,Anna Test,12345678,2025-03-04 10:15,They want it Second…,2025-03-05 10:15,Old Colleague,<p>They want it</p><p>Second line</p>,Website,101
            CSV, 'notes', true));
        $this->assertSame(['1', '0', '0'], $this->counts($page));

        $this->em->clear();
        $note = $this->em->getRepository(Note::class)->findOneBy([]);
        $this->assertSame("They want it\nSecond line", $note?->getText());
        $this->assertSame('Anna Test', $note->getCreatedByUser());
        $this->assertSame('2025-03-04', $note->getDateAdded()?->format('Y-m-d'));
    }

    public function testImportingAgainCorrectsTheDays(): void
    {
        $files = [
            'deals' => "Record ID,Deal Name,Deal Stage,Close Date,Create Date,Date entered current stage\n1,Won,Won,2026-01-10 12:00,2026-01-05 12:00,2026-01-09 12:00\n2,No date,Lost,,2026-01-05 12:00,2026-01-09 12:00",
            'tasks' => "Record ID,Task Title,Associated Deal IDs,Created at\n3,Call,1,2026-01-05 12:00",
            'notes' => "Record ID,Note body,Associated Deal IDs,Activity date\n4,Hello,1,2026-01-05 12:00",
        ];
        $this->import($this->upload($files['deals'], 'deals', true));
        foreach ($this->deals() as $deal) {
            $deal->setClosedAt(new \DateTime());
            $this->em->persist($deal);
        }
        $this->em->flush();

        // From Deals > Import, a deal keeps the day it was closed here
        $this->import($this->upload($files['deals']));
        $this->assertSame((new \DateTime())->format('Y-m-d'), $this->deals()['Won']->getClosedAt()?->format('Y-m-d'));

        foreach (['UTC' => '12:00', 'America/New_York' => '17:00'] as $zone => $time) {
            foreach ($files as $type => $file) {
                $form = $this->upload($file, $type, true)->filter('#import-options')->form();
                $form['timeZone']->setValue($zone);
                $this->import($this->send($form, 'update'));
            }
            $deals = $this->deals();
            $this->assertSame('2026-01-05 '.$time, $deals['Won']->getDateAdded()?->format('Y-m-d H:i'));
            $this->assertSame('2026-01-10 '.$time, $deals['Won']->getClosedAt()?->format('Y-m-d H:i'));
            $this->assertSame('2026-01-09 '.$time, $deals['No date']->getClosedAt()?->format('Y-m-d H:i'));
            $this->assertSame('2026-01-05 '.$time, $this->em->getRepository(Task::class)->findOneBy([])?->getDateAdded()?->format('Y-m-d H:i'));
            $this->assertSame('2026-01-05 '.$time, $this->em->getRepository(Note::class)->findOneBy([])?->getDateAdded()?->format('Y-m-d H:i'));
        }
    }

    /**
     * HubSpot can leave out the stage of a deal, and still say that it was won or lost.
     */
    public function testClosedDealsWithoutAStage(): void
    {
        $sales = $this->em->getRepository(Stage::class)->findOneBy(['name' => 'Lost'])?->getPipeline();
        $this->createPipeline('Partners');
        $this->em->flush();
        $file = <<<'CSV'
            Record ID,Deal Name,Pipeline,Deal Stage,Is Closed Won,Is closed lost,Close Date,Date entered current stage,Create Date
            1,Lost,,,false,true,2025-03-10 12:00,2025-03-08 12:00,2025-02-01 12:00
            2,Won,Partners,,true,false,2025-04-10 12:00,,2025-02-01 12:00
            3,Lost without a close date,Partners,,false,true,,2025-03-08 12:00,2025-02-01 12:00
            4,Only created,,,false,true,,,2025-02-01 12:00
            5,Nobody knows when,,,true,false,,,
            6,Open,,,false,false,,,2025-02-01 12:00
            7,The stage wins,Sales,Proposal,false,true,,,2025-02-01 12:00
            8,Lost in its stage,Sales,Lost,true,false,,,2025-02-01 12:00
            CSV;
        $form = $this->upload($file, 'deals', true)->filter('#import-options')->form();
        $form['pipeline']->setValue((string) $sales->getId());
        $page = $this->send($form, 'update');
        $this->assertSame(['8', '0', '0'], $this->counts($page));
        $this->assertSame('1 deal will be open in the first stage of its pipeline, because the file has no stage for it.', trim($page->filter('#import-without-stage')->text()));
        $this->assertSame(["Row 6: The deal is closed, but the file doesn't say when. It will count as closed today."], $page->filter('#import-row-warnings li')->each(static fn (Crawler $row): string => $row->text()));
        $this->import($page);

        $this->assertSame([
            'Lost'                      => ['Sales', 'Lost', '2025-03-10'],
            'Won'                       => ['Partners', 'Won', '2025-04-10'],
            'Lost without a close date' => ['Partners', 'Lost', '2025-03-08'],
            'Only created'              => ['Sales', 'Lost', '2025-02-01'],
            'Nobody knows when'         => ['Sales', 'Won', (new \DateTime())->format('Y-m-d')],
            'Open'                      => ['Sales', 'Lead', null],
            'The stage wins'            => ['Sales', 'Proposal', null],
            'Lost in its stage'         => ['Sales', 'Lost', '2025-02-01'],
        ], $this->places());
    }

    public function testClosedDealsWithoutAStageStayWhereTheyWereMoved(): void
    {
        $file = "Record ID,Deal Name,Deal Stage,Is closed lost,Create Date\n1,Back again,,true,2025-02-01 12:00\n2,Still lost,,true,2025-02-01 12:00\n3,Lost by name,Lost,true,2025-02-01 12:00";
        $this->import($this->upload($file, 'deals', true));
        $deals = $this->deals();
        $deals['Back again']->setStage($this->em->getRepository(Stage::class)->findOneBy(['name' => 'Proposal']));
        $deals['Still lost']->setClosedAt(new \DateTime('2025-06-01 12:00'));
        $deals['Lost by name']->setClosedAt(new \DateTime('2025-06-01 12:00'));
        array_map($this->em->persist(...), array_values($deals));
        $this->em->flush();

        $page = $this->upload($file, 'deals', true);
        $this->assertCount(0, $page->filter('#import-without-stage'));
        $this->assertSame(['0', '3', '0'], $this->counts($this->import($page)));
        // The day of creating is only a guess, so it doesn't replace a day that is known
        $this->assertSame([
            'Back again'   => ['Sales', 'Proposal', null],
            'Still lost'   => ['Sales', 'Lost', '2025-06-01'],
            'Lost by name' => ['Sales', 'Lost', '2025-06-01'],
        ], $this->places());
    }

    public function testClosedDealsOfAPipelineThatIsNotInMautic(): void
    {
        $partners = $this->createPipeline('Partners');
        $this->em->flush();
        $page = $this->upload("Record ID,Deal Name,Pipeline,Deal Stage,Is closed lost\n1,Lost,Old pipeline,,true\n2,Open,Old pipeline,,false", 'deals', true);
        $this->assertSame(['0', '0', '2'], $this->counts($page));

        // The chosen stage is for open deals, and tells the pipeline of the others
        $form = $page->filter('#import-options')->form();
        $form['stages[1][id]']->setValue((string) $this->stage($partners, 'Proposal')->getId());
        $this->import($this->send($form, 'update'));
        $this->assertSame(['Lost' => ['Partners', 'Lost'], 'Open' => ['Partners', 'Proposal']], array_map(static fn (array $place): array => array_slice($place, 0, 2), $this->places()));
    }

    public function testAPipelineWithoutALostStage(): void
    {
        $sales = $this->em->getRepository(Stage::class)->findOneBy(['name' => 'Lost'])?->getPipeline();
        $this->em->remove($this->stage($sales, 'Lost'));
        $this->em->flush();

        // It has to be open then, and the preview says so
        $page = $this->upload("Record ID,Deal Name,Deal Stage,Is closed lost\n1,Lost,,true", 'deals', true);
        $this->assertCount(1, $page->filter('#import-without-stage'));
        $this->import($page);
        $this->assertSame(['Lost' => ['Sales', 'Lead', null]], $this->places());
    }

    public function testOtherFilesHaveNoColumnsOfHubSpot(): void
    {
        $file = "Record ID,Deal Name,Deal Stage,Is closed lost\n1,Shop,,true";
        $this->assertCount(1, $this->upload($file, 'deals', true)->filter('#import-columns option[value=is_lost][selected]'));

        $page = $this->upload($file);
        $this->assertCount(0, $page->filter('option[value=is_lost]'));
        $this->import($page);
        $this->assertSame(['Shop' => ['Sales', 'Lead', null]], $this->places());
    }

    public function testMissingContactsAreNamed(): void
    {
        $contact = new Lead();
        $contact->setEmail('jane@acme.example');
        $this->em->persist($contact);
        $this->em->flush();
        $this->import($this->upload(self::DEALS, 'deals', true));

        $page = $this->upload(<<<'CSV'
            Record ID,Task Title,Contact email,Associated Contact
            1,Somebody is here,,Tom Nowak (tom@acme.example);Jane Doe (jane@acme.example)
            2,Nobody is here,,Tom Nowak (tom@acme.example)
            3,No address,,Bob Smith
            4,Nobody at all,,
            CSV, 'tasks', true);
        $this->assertSame(['4', '0', '0'], $this->counts($page));
        $this->assertSame([
            "Row 3: Contact Tom Nowak isn't in Mautic, so it will be left out.",
            "Row 4: “Bob Smith” has no email address, so this person can't be matched.",
        ], $page->filter('#import-row-warnings li')->each(static fn (Crawler $row): string => $row->text()));
        $this->import($page);
        $this->em->clear();
        $tasks = $this->em->getRepository(Task::class)->findBy([], ['id' => 'ASC']);
        $this->assertSame(['jane@acme.example', null, null, null], array_map(static fn (Task $task): ?string => $task->getContact()?->getEmail(), $tasks));

        // A note without a deal has nowhere to go
        $page = $this->upload("Record ID,Note body,Associated Deal IDs,Associated Contact\n1,On the deal,101,Tom (tom@acme.example)\n2,Lost,,Tom (tom@acme.example)", 'notes', true);
        $this->assertSame(['1', '0', '1'], $this->counts($page));
        $this->assertStringContainsString("Contact Tom isn't in Mautic", $page->filter('#import-row-warnings')->text());
    }

    public function testNotesWithoutAnIdAreNotImportedTwice(): void
    {
        $this->import($this->upload(self::DEALS, 'deals', true));
        $notes = "Note body,Deal name\nHello,Website\nHello,Shop\n";
        $this->assertSame(['2', '0', '0'], $this->counts($this->import($this->upload($notes, 'notes', true))));
        $this->assertSame(['0', '2', '0'], $this->counts($this->upload($notes, 'notes', true)));
    }

    public function testOnlyWithThePermission(): void
    {
        $this->loginAs($this->createUser('seller', self::OWN));
        $this->client->request('GET', '/s/mautomic-crm/settings/hubspot');

        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @return array<string, array{string|null, string|null, string|null}> pipeline, stage and day of closing by the name of the deal
     */
    private function places(): array
    {
        return array_map(static fn (Deal $deal): array => [$deal->getPipeline()?->getName(), $deal->getStage()?->getName(), $deal->getClosedAt()?->format('Y-m-d')], $this->deals());
    }

    private function wizard(): Crawler
    {
        $this->em->clear();
        $page = $this->client->request('GET', '/s/mautomic-crm/settings/hubspot');
        $this->assertResponseIsSuccessful();

        return $page;
    }
}
