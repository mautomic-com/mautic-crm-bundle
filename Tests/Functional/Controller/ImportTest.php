<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\Import;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\ImportTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;

class ImportTest extends MauticMysqlTestCase
{
    use ImportTrait;
    use RecordsTrait;
    use UsersTrait;

    private const HUBSPOT = <<<'CSV'
        "Record ID","Deal Name","Deal Stage","Close Date","Amount","Deal owner","Associated Company","Associated Contact","Unknown thing"
        "101","Website for Acme","Proposal","2027-02-15 10:30","12,500.50","Admin User","Acme","Jane Doe (jane@acme.example)","x"
        "102","Shop for Beta","Demo booked","2027-03-01","4000","Kim Lost (kim@old.example)","Beta","","x"
        "103","Old project","Won","2026-01-10","900","","Acme","","x"
        "104","Broken amount","Lead","2027-03-01","a lot","","","","x"
        CSV;

    private Pipeline $pipeline;

    protected function setUp(): void
    {
        $this->setUpImport();
        parent::setUp();

        $this->pipeline = $this->createPipeline();
        $this->em->flush();
    }

    protected function beforeTearDown(): void
    {
        $this->removeImportFolder();
    }

    public function testDealsFromHubSpot(): void
    {
        $page = $this->upload(self::HUBSPOT);
        $this->assertSame(['2', '0', '2'], $this->counts($page));
        $this->assertStringContainsString('Row 3: Stage “Demo booked” does not exist.', $page->filter('#import-row-errors')->text());
        $this->assertStringContainsString('Row 5: Amount: “a lot” isn\'t an amount.', $page->filter('#import-row-errors')->text());
        $this->assertStringContainsString('Kim Lost (kim@old.example)', $page->filter('#import-users')->text());
        $this->assertSame('', $page->filter('#import-column-8 option[selected]')->count() ? 'x' : '');
        // Nothing is saved by looking
        $this->assertCount(0, $this->em->getRepository(Deal::class)->findAll());
        $this->assertCount(0, $this->em->getRepository(Lead::class)->findBy(['email' => 'jane@acme.example']));

        // The deals of the missing stage go to another one
        $form = $page->filter('#import-options')->form();
        $form['stages[1][id]']->setValue((string) $this->stage($this->pipeline, 'Proposal')->getId());
        $form['users[1][id]']->setValue('0');
        $page = $this->send($form, 'update');
        $this->assertSame(['3', '0', '1'], $this->counts($page));
        $this->assertStringContainsString('Import 3 deals', $page->filter('#import-start')->text());

        $this->em->clear();
        $page = $this->import($page);
        $this->assertSame(['3', '0', '1'], $this->counts($page));

        $deals = $this->deals();
        $this->assertSame(['Website for Acme', 'Shop for Beta', 'Old project'], array_keys($deals));
        $website = $deals['Website for Acme'];
        $this->assertSame('101', $website->getExternalId());
        $this->assertSame('12500.50', $website->getAmount());
        $this->assertSame('2027-02-15', $website->getCloseDate()?->format('Y-m-d'));
        $this->assertSame('Proposal', $website->getStage()?->getName());
        $this->assertSame('admin', $website->getOwner()?->getUserIdentifier());
        $this->assertSame('Acme', $website->getCompany()?->getName());
        $this->assertSame('jane@acme.example', $website->getContact()?->getEmail());
        $this->assertSame('Jane', $website->getContact()->getFirstname());
        $this->assertSame('Proposal', $deals['Shop for Beta']->getStage()?->getName());
        $this->assertNull($deals['Shop for Beta']->getOwner());
        // Closed when it was closed, not today
        $this->assertSame('2026-01-10', $deals['Old project']->getClosedAt()?->format('Y-m-d'));
        $this->assertCount(1, $this->em->getRepository(Company::class)->findBy(['name' => 'Acme']));

        $skipped = $this->download($page->filter('#import-skipped')->attr('href'));
        $this->assertStringContainsString('"Why it was skipped"', $skipped);
        $this->assertStringContainsString('104,"Broken amount"', $skipped);
        $this->assertStringNotContainsString('Website', $skipped);

        // The file with personal data doesn't stay
        $this->assertCount(1, glob($this->folder.'/imports/*') ?: []);

        // The same file again: the choices are remembered, and nothing is created twice
        $page = $this->upload(str_replace('12,500.50', '13000', self::HUBSPOT));
        $this->assertSame(['0', '3', '1'], $this->counts($page));
        $page = $this->import($page);
        $this->assertSame(['0', '3', '1'], $this->counts($page));
        $deals = $this->deals();
        $this->assertCount(3, $deals);
        $this->assertSame('13000.00', $deals['Website for Acme']->getAmount());
        $this->assertCount(1, $deals['Website for Acme']->getPeople());
    }

    public function testDealsKeepTheDayTheyCameToTheirStage(): void
    {
        $file = <<<'CSV'
            Record ID,Deal Name,Deal Stage,Close Date,Date entered current stage
            1,Waiting,Proposal,,2026-03-01 12:00
            2,Lost without a date,Lost,,2026-02-16 19:08
            3,Won,Won,2026-01-10 12:00,2026-01-12 12:00
            4,Nobody knows when,Lost,,
            5,From the future,Lead,,2099-01-01 12:00
            CSV;
        $page = $this->upload($file);
        $this->assertSame(['Row 5: The deal is closed, but the file doesn\'t say when. It will count as closed today.'], $page->filter('#import-row-warnings li')->each(static fn (Crawler $row): string => $row->text()));
        $this->import($page);

        $deals = $this->deals();
        $today = (new \DateTime())->format('Y-m-d');
        $this->assertSame('2026-03-01', $deals['Waiting']->getStageSince()?->format('Y-m-d'));
        $this->assertNull($deals['Waiting']->getClosedAt());
        $this->assertSame('2026-02-16', $deals['Lost without a date']->getClosedAt()?->format('Y-m-d'));
        $this->assertNull($deals['Lost without a date']->getCloseDate());
        $this->assertSame('2026-01-10', $deals['Won']->getClosedAt()?->format('Y-m-d'));
        $this->assertSame('2026-01-12', $deals['Won']->getStageSince()?->format('Y-m-d'));
        $this->assertSame($today, $deals['Nobody knows when']->getClosedAt()?->format('Y-m-d'));
        $this->assertSame($today, $deals['From the future']->getStageSince()?->format('Y-m-d'));

        // Imported before this column was known
        $deals['Waiting']->setStageSince(new \DateTime());
        $this->em->persist($deals['Waiting']);
        $this->em->flush();
        $this->assertStringStartsWith($today, (string) $this->connection->fetchOne('SELECT stage_since FROM '.MAUTIC_TABLE_PREFIX."mautomic_deals WHERE name = 'Waiting'"));
        $this->import($this->upload($file));
        $this->assertSame('2026-03-01', $this->deals()['Waiting']->getStageSince()?->format('Y-m-d'));
        $this->assertCount(0, $this->em->getRepository(DealStageChange::class)->findAll());

        // A later file has the next stage, and a file without a stage changes nothing
        $this->import($this->upload("Record ID,Deal Name,Deal Stage,Date entered current stage\n1,Waiting,Won,2026-04-01 12:00"));
        $this->import($this->upload("Record ID,Deal Name,Date entered current stage\n1,Waiting,2026-05-01 12:00"));
        $this->assertSame('2026-04-01', $this->deals()['Waiting']->getStageSince()?->format('Y-m-d'));
        $changes = $this->em->getRepository(DealStageChange::class)->findAll();
        $this->assertCount(1, $changes);
        $this->assertSame(['2026-03-01', '2026-04-01'], [$changes[0]->getFromSince()?->format('Y-m-d'), $changes[0]->getChangedAt()->format('Y-m-d')]);
    }

    public function testAnEmptyCellDoesNotDeleteAnything(): void
    {
        $this->import($this->upload(self::HUBSPOT));
        $page = $this->import($this->upload("Record ID,Deal Name,Amount\n101,,\n103,New name,"));

        $this->assertSame(['0', '2', '0'], $this->counts($page));
        $deals = $this->deals();
        $this->assertSame('12500.50', $deals['Website for Acme']->getAmount());
        $this->assertSame('Won', $deals['New name']->getStage()?->getName());
        $this->assertSame('2026-01-10', $deals['New name']->getClosedAt()?->format('Y-m-d'));
    }

    public function testTheExportCanBeImported(): void
    {
        $deal = $this->createDeal('=Formula', $this->pipeline, 'Proposal', null, '1500', 'PLN');
        $this->em->flush();
        $this->client->request('POST', '/s/mautomic/deals/export/csv', ['columns' => ['id', 'name', 'stage', 'pipeline', 'amount', 'currency'], 'separator' => 'semicolon']);
        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertStringContainsString('Formula', $csv);

        $page = $this->upload(str_replace(';1500', ';1700', $csv));
        $this->assertSame(['0', '1', '0'], $this->counts($page));
        $this->import($page);

        $deals = $this->deals();
        $this->assertSame(['=Formula'], array_keys($deals));
        $this->assertSame('1700.00', $deals['=Formula']->getAmount());
        $this->assertSame('PLN', $deals['=Formula']->getCurrency());
        $this->assertSame($deal->getId(), $deals['=Formula']->getId());
    }

    public function testFilesThatCannotBeRead(): void
    {
        foreach (["PK\x03\x04zip" => 'isn\'t a CSV file', "Deal Name\n" => 'The file has no rows.', "Deal Name\nCaf\xe9" => 'accented letters'] as $content => $message) {
            $page = $this->upload((string) $content);
            $this->assertStringContainsString($message, $page->text());
            $this->assertCount(1, $page->filter('#import-upload'));
        }
        $this->assertCount(0, $this->em->getRepository(Import::class)->findAll());
    }

    public function testDiscard(): void
    {
        $page = $this->upload(self::HUBSPOT);
        $this->client->submit($page->filter('#import-delete')->form());

        $this->assertCount(0, $this->em->getRepository(Import::class)->findAll());
        $this->assertCount(0, glob($this->folder.'/imports/*') ?: []);
        $this->assertCount(0, $this->em->getRepository(Deal::class)->findAll());
    }

    public function testTheCommandFinishesAnImport(): void
    {
        $page = $this->upload(self::HUBSPOT);
        $this->send($page->filter('#import-options')->form(), 'import');

        $output = $this->testSymfonyCommand('mautomic:import');
        $this->assertSame(0, $output->getStatusCode(), $output->getDisplay());
        $this->assertStringContainsString('2 created, 0 updated, 2 skipped', $output->getDisplay());
        $this->assertCount(2, $this->deals());
        $this->assertSame('admin', $this->em->find(User::class, $this->deals()['Website for Acme']->getCreatedBy())?->getUserIdentifier());
    }

    public function testTheCommandDeletesOldFiles(): void
    {
        $this->import($this->upload(self::HUBSPOT));
        $this->upload(self::HUBSPOT);
        $table = MAUTIC_TABLE_PREFIX.'mautomic_imports';
        $this->connection->executeStatement("UPDATE {$table} SET added_at = :old", ['old' => (new \DateTime('-31 days'))->format('Y-m-d H:i:s')]);
        $this->assertNotEmpty(glob($this->folder.'/imports/*'));

        $this->testSymfonyCommand('mautomic:import');
        $this->assertSame([], glob($this->folder.'/imports/*'));
        // What was imported stays on the list, without the file
        $this->assertSame([Import::STATUS_DONE], $this->connection->fetchFirstColumn("SELECT status FROM {$table}"));
    }

    public function testAnEmptyRequiredFieldIsAWarning(): void
    {
        $field = new DealField();
        $field->setLabel('Source');
        $field->setAlias('source');
        $field->setType('text');
        $field->setIsRequired(true);
        $field->setIsPublished(true);
        $this->em->persist($field);
        $this->em->flush();

        $page = $this->upload("Record ID,Deal Name,Stage\n101,First,Lead");
        $this->assertStringContainsString('“Source” is required and empty.', $page->text());
        $this->assertSame(['1', '0', '0'], $this->counts($this->import($page)));

        // An update says nothing about a field that isn't in the file
        $page = $this->upload("Record ID,Deal Name,Stage\n101,Second,Lead");
        $this->assertStringNotContainsString('is required and empty', $page->text());
    }

    public function testTheCommandReadsTimesInTheTimeZoneOfThePerson(): void
    {
        $this->createDeal('Website', $this->pipeline);
        $admin = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->em->persist($admin->setTimezone('Asia/Tokyo'));
        $this->em->flush();
        $page = $this->upload("Title,Deal,Due date\nCall,Website,2027-01-05 09:30", 'tasks');
        $this->send($page->filter('#import-options')->form(), 'import');
        $this->testSymfonyCommand('mautomic:import');

        $this->assertSame('2027-01-05 00:30:00', $this->connection->fetchOne('SELECT due_date FROM '.MAUTIC_TABLE_PREFIX.'mautomic_tasks'));
    }

    public function testDealsWithoutAStageAreCounted(): void
    {
        $file = "Record ID,Deal Name,Pipeline,Deal Stage\n1,Nothing,,\n2,Only the pipeline,Sales,\n3,Both,Sales,Proposal";
        $page = $this->upload($file);
        $this->assertSame('2 deals will be open in the first stage of their pipeline, because the file has no stage for them.', trim($page->filter('#import-without-stage')->text()));
        $this->assertCount(0, $page->filter('#import-row-warnings'));
        $this->import($page);
        $this->assertSame(['Lead', 'Lead', 'Proposal'], array_values(array_map(static fn (Deal $deal): ?string => $deal->getStage()?->getName(), $this->deals())));

        // They are here now, so an update leaves them where they are
        $this->assertCount(0, $this->upload($file)->filter('#import-without-stage'));
    }

    public function testColumnsThatAreLeftOutAreFolded(): void
    {
        $headers = static fn (Crawler $page, string $table): array => $page->filter($table.' tbody label')->each(static fn (Crawler $label): string => $label->text());
        $page    = $this->upload("Empty,Deal ID,Unknown,Deal Name\n,7,x,Website");
        $this->assertSame(['Deal ID', 'Deal Name'], $headers($page, '#import-columns'));
        $this->assertSame(['Unknown', 'Empty'], $headers($page, '#import-unused-columns'));
        $this->assertSame('2 columns are left out', $page->filter('details summary')->text());
        $this->assertNull($page->filter('details')->attr('open'));

        // Another column takes the place of the first one
        $form = $page->filter('#import-options')->form();
        $form['mapping[3]']->setValue('');
        $form['mapping[2]']->setValue('name');
        $page = $this->send($form, 'update');
        $this->assertSame(['Deal ID', 'Unknown'], $headers($page, '#import-columns'));
        $this->import($page);
        $this->assertSame(['x'], array_keys($this->deals()));

        // Something is missing, so all columns are there to choose from
        $this->assertNotNull($this->upload("Something\nx")->filter('details')->attr('open'));
    }

    public function testTimesInAnotherTimeZone(): void
    {
        $page = $this->upload("Record ID,Deal Name,Deal Stage,Close Date,Create Date\n1,Won,Won,2026-01-10 23:30,2026-01-05 22:00\n2,Open,Lead,2026-01-10,2026-01-05");
        $form = $page->filter('#import-options')->form();
        $this->assertSame('UTC', $form['timeZone']->getValue());
        $form['timeZone']->setValue('America/New_York');
        $page = $this->send($form, 'update');
        $this->assertSame('America/New_York', $page->filter('#import-time-zone option[selected]')->attr('value'));
        $this->send($page->filter('#import-options')->form(), 'import');
        $this->testSymfonyCommand('mautomic:import');

        $rows = $this->connection->fetchAllAssociative('SELECT date_added, close_date, closed_at FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals ORDER BY external_id');
        $this->assertSame(['date_added' => '2026-01-06 03:00:00', 'close_date' => '2026-01-10', 'closed_at' => '2026-01-11 04:30:00'], $rows[0]);
        $this->assertSame(['date_added' => '2026-01-05 00:00:00', 'close_date' => '2026-01-10', 'closed_at' => null], $rows[1]);
    }

    public function testPermissions(): void
    {
        $hers = $this->createDeal('Hers', $this->pipeline, 'Lead', $this->createUser('anna', self::OWN));
        $hers->setExternalId('101');
        $this->em->flush();
        $page = $this->upload(self::HUBSPOT);
        $file = (string) $page->filter('#import-options')->attr('action');

        $this->loginAs($this->createUser('piotr', self::OWN));
        $this->client->request('GET', $file);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());

        $page = $this->upload(self::HUBSPOT);
        $this->assertStringContainsString("Row 2: You don't have permission to change this record.", $page->filter('#import-row-errors')->text());
        // Without the right to create contacts and companies, the deals come without them
        $this->assertStringContainsString("Company “Acme” isn't in Mautic, and you don't have permission to create it.", $page->filter('#import-row-warnings')->text());
        $this->import($page);
        $this->assertCount(0, $this->em->getRepository(Company::class)->findAll());
        $this->assertSame('Hers', $this->em->getRepository(Deal::class)->findOneBy(['externalId' => '101'])?->getName());

        $this->loginAs($this->createUser('reader', ['mautomic_crm:deals' => ['viewown']]));
        $this->client->request('GET', '/s/mautomic/imports/deals');
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testAnUpdateKeepsWhatTheFileDoesNotSay(): void
    {
        $sales = $this->createDeal('Open', $this->pipeline, 'Proposal', null, '100', 'PLN');
        $sales->setExternalId('1');
        $won = $this->createDeal('Won', $this->pipeline, 'Won', null, '100', null);
        $won->setExternalId('2')->setClosedAt(new \DateTime('2026-01-10'));
        $this->createPipeline('Partners');
        $this->em->flush();

        $page = $this->import($this->upload("Record ID,Deal Name,Pipeline,Amount,Close date\n1,Open,Sales,200,2030-01-01\n2,Won,Sales,200,2026-02-20\n1,Open,Partners,300,"));
        $this->assertSame(['0', '2', '1'], $this->counts($page));
        $deals = $this->deals();
        $this->assertSame(['Proposal', 'PLN', '200.00'], [$deals['Open']->getStage()?->getName(), $deals['Open']->getCurrency(), $deals['Open']->getAmount()]);
        $this->assertSame(['Won', '2026-01-10', '2026-02-20'], [$deals['Won']->getStage()?->getName(), $deals['Won']->getClosedAt()?->format('Y-m-d'), $deals['Won']->getCloseDate()?->format('Y-m-d')]);
        $this->assertNotNull($deals['Won']->getCurrency());
        $this->assertStringContainsString('another pipeline than “Partners”', $this->download($page->filter('#import-skipped')->attr('href')));
    }

    public function testOnlyThePersonWhoStartedItImports(): void
    {
        $anna = $this->createUser('anna', self::OWN);
        $this->loginAs($anna);
        $page = $this->upload("Deal Name\nHers");
        $form = $page->filter('#import-options')->form();
        $this->send($form, 'import');

        $this->loginAs($this->em->getRepository(User::class)->findOneBy(['username' => 'admin']));
        $page = $this->client->request('GET', $form->getUri());
        $this->assertSame(1, preg_match('/_token: "([^"]+)"/', $page->html(), $token));
        $this->setCsrfHeader();
        $this->client->request('POST', $form->getUri().'/run', ['_token' => $token[1]]);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame([false, false, 0], [$answer['isRun'], $answer['done'], $answer['processed']]);

        $this->testSymfonyCommand('mautomic:import');
        $this->assertSame($anna->getId(), $this->deals()['Hers']->getCreatedBy());
    }

    public function testTheCommandGoesOnAfterAnImportOfADeletedUser(): void
    {
        foreach (['First', 'Second'] as $name) {
            $this->send($this->upload("Deal Name\n".$name)->filter('#import-options')->form(), 'import');
        }
        $first = (int) $this->connection->fetchOne('SELECT MIN(id) FROM '.MAUTIC_TABLE_PREFIX.'mautomic_imports');
        $this->connection->update(MAUTIC_TABLE_PREFIX.'mautomic_imports', ['added_by' => 9999], ['id' => $first]);
        $this->em->clear();

        $output = $this->testSymfonyCommand('mautomic:import');
        $this->assertSame(1, $output->getStatusCode());
        $this->assertStringContainsString('the user who started it does not exist', $output->getDisplay());
        $this->assertSame(['Second'], array_keys($this->deals()));
        $this->assertStringNotContainsString('ERROR', $this->testSymfonyCommand('mautomic:import')->getDisplay());
    }

    public function testMovingFromHubSpotNeedsThePermissionForSettings(): void
    {
        $this->loginAs($this->createUser('anna', self::OWN));
        $this->client->request('GET', '/s/mautomic/imports/deals?hubspot=1');
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }
}
