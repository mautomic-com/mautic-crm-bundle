<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DashboardBundle\Entity\Widget;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\DealStageChange;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\EventListener\ReportSubscriber;
use MauticPlugin\MautomicCrmBundle\Report\DealGraphs;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class ReportSubscriberTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private const REPORTS = ['report:reports' => ['viewown', 'viewother', 'create', 'editown']];

    private const OTHERS = ['mautomic_crm:deals' => ['viewown', 'viewother']];

    protected function setUp(): void
    {
        // A widget keeps its content for some minutes, as in Mautic after the installation
        $this->configParams['cached_data_timeout'] = 10;
        parent::setUp();
    }

    public function testEveryColumnCanBeShownFilteredAndGrouped(): void
    {
        $pipeline = $this->createPipeline();
        $deal     = $this->createDeal('Website', $pipeline, 'Won', $this->getAdmin(), '1500.50');
        $deal->setClosedAt(new \DateTime());
        $deal->setContact($this->createContact('Anna'));
        $deal->setCompany($this->createCompany('Acme'));
        foreach (DealField::SUPPORTED_TYPES as $type) {
            $this->setField($deal, $this->createField($type), ['number' => '12.5', 'select' => 'Inbound', 'date' => '2026-05-06', 'boolean' => '1'][$type] ?? 'Some text');
        }
        $this->em->persist(new DealStageChange($deal, $this->stage($pipeline, 'Lead'), $this->stage($pipeline, 'Won'), new \DateTime(), $this->getAdmin()));
        $this->em->flush();

        foreach ([ReportSubscriber::DEALS, ReportSubscriber::CLOSED, ReportSubscriber::STAGE_CHANGES] as $source) {
            $columns = array_keys($this->getReportModel()->getColumnList($source)->choices);
            $this->assertContains('l.email', $columns);
            $this->assertContains('comp.companyname', $columns);
            $rows = $this->getRows($this->createReport($source, $columns));
            $this->assertCount(1, $rows);
            $this->assertCount(count($columns), $rows[0]);

            $filters = $this->getReportModel()->getFilterList($source);
            foreach ($filters->operatorChoices as $column => $operators) {
                if (!preg_match('/^(d|s|p|lr|sc|cf\d+)\./', (string) $column)) {
                    continue;
                }
                foreach (array_keys($operators) as $operator) {
                    $type  = $filters->definitions[$column]['type'];
                    $value = ['int' => '1', 'float' => '1', 'date' => '2026-05-06', 'datetime' => '2026-05-06 10:00', 'bool' => '1'][$type]
                        ?? array_key_first($filters->definitions[$column]['list'] ?? ['text' => '']) ?? '1';
                    $this->getRows($this->createReport($source, ['d.name'], [self::filter((string) $column, $operator, (string) $value)]));
                }
            }

            foreach (preg_grep('/^(d|s|p|lr|sc|cf\d+)\./', $columns) ?: [] as $column) {
                $grouped = $this->createReport($source, [$column], [], [$column], [['column' => 'd.amount', 'function' => 'SUM']]);
                $grouped->setTableOrder([['column' => $column, 'direction' => 'DESC']]);
                $this->assertSame('1500.50', $this->getRows($grouped)[0]['SUM d.amount'], $column);
            }
        }
    }

    public function testValuesOfADeal(): void
    {
        $pipeline = $this->createPipeline();
        $reason   = new LostReason();
        $reason->setName('Price');
        $this->em->persist($reason);
        $deal = $this->createDeal('Website', $pipeline, 'Lost', $this->getAdmin(), '1500.50');
        $deal->setSource('Trade fair');
        $deal->setCloseDate(new \DateTime('2026-05-06'));
        $deal->setClosedAt(new \DateTime());
        $deal->setLostReason($reason);
        $deal->setLostComment('Too expensive');
        $number = $this->createField('number');
        $this->setField($deal, $number, '12.5');
        $this->em->flush();

        $rows = $this->getRows($this->createReport(ReportSubscriber::DEALS, [
            'd.name', 'd.amount', 'd.currency', 'p.name', 's.name', 's.probability', 's.stage_type', 'd.owner_id', 'd.source', 'lr.name',
            'd.lost_comment', 'd.close_date', 'cf'.$number->getId().'.value',
        ]));

        $admin = $this->getAdmin();
        $this->assertSame([[
            'deal_name'                    => 'Website',
            'deal_amount'                  => '1500.50',
            'deal_currency'                => 'EUR',
            'deal_pipeline'                => 'Sales',
            'deal_stage'                   => 'Lost',
            'deal_probability'             => '0',
            'deal_outcome'                 => 'Lost',
            'deal_owner'                   => $admin->getFirstName().' '.$admin->getLastName(),
            'deal_source'                  => 'Trade fair',
            'deal_lost_reason'             => 'Price',
            'deal_lost_comment'            => 'Too expensive',
            'deal_close_date'              => '2026-05-06',
            'deal_field_'.$number->getId() => '12.5',
        ]], $rows);
    }

    public function testFiltersByCustomFieldsAndLists(): void
    {
        $sales    = $this->createPipeline();
        $partners = $this->createPipeline('Partners');
        $number   = $this->createField('number');
        $small    = $this->createDeal('Small', $sales, 'Lead');
        $big      = $this->createDeal('Big', $partners, 'Won', $this->getAdmin());
        $this->createDeal('Without', $sales, 'Proposal');
        $this->setField($small, $number, '9');
        $this->setField($big, $number, '100');
        $this->em->flush();

        $field = 'cf'.$number->getId().'.value';
        // As a number: as a text "9" would be more than "100"
        $this->assertSame(['Big'], $this->getNames([self::filter($field, 'gt', '10')]));
        $this->assertSame(['Without'], $this->getNames([self::filter($field, 'empty', '')]));
        $this->assertSame(['Big'], $this->getNames([self::filter('d.pipeline_id', 'eq', (string) $partners->getId())]));
        $this->assertSame(['Small', 'Without'], $this->getNames([self::filter('s.stage_type', 'eq', 'open')]));
        $this->assertSame(['Small', 'Without'], $this->getNames([self::filter('d.owner_id', 'empty', '')]));
        $this->assertSame(['Small'], $this->getNames([self::filter('d.stage_id', 'eq', (string) $this->stage($sales, 'Lead')->getId())]));

        // The filter of a saved report stays when the field is no longer published
        $number->setIsPublished(false);
        $this->em->flush();
        $this->assertSame(['Big'], $this->getNames([self::filter($field, 'neq', '9'), self::filter($field, 'notEmpty', '')]));
    }

    public function testDatesAreAboutTheDayOfCreationOrTheDayOfClosing(): void
    {
        $pipeline = $this->createPipeline();
        $oldWon   = $this->createDeal('Old, won now', $pipeline, 'Won');
        $oldWon->setDateAdded(new \DateTime('-1 year'));
        $oldWon->setClosedAt(new \DateTime());
        $wonBefore = $this->createDeal('New, won before', $pipeline, 'Won');
        $wonBefore->setClosedAt(new \DateTime('-1 year'));
        $this->createDeal('New and open', $pipeline);
        $this->createDeal('Unpublished', $pipeline)->setIsPublished(false);
        $this->em->flush();

        $this->assertSame(['New and open', 'New, won before'], $this->getNames([]));
        $this->assertSame(['Old, won now'], $this->getNames([], ReportSubscriber::CLOSED));
    }

    public function testShowsOnlyDealsTheReaderMaySee(): void
    {
        $seller  = $this->createUser('seller', self::OWN + self::REPORTS);
        $manager = $this->createUser('manager', self::OTHERS + self::REPORTS);
        $guest   = $this->createUser('guest', self::REPORTS);
        $this->createThreeDeals($seller);
        $report = $this->createReport(ReportSubscriber::DEALS, ['d.name'], [], [], [], [DealGraphs::BY_STAGE]);
        $this->getReportModel()->saveEntity($report);

        foreach ([[$seller, ['Created by seller', 'Deal of seller']], [$manager, ['Created by seller', 'Deal of admin', 'Deal of seller']], [$guest, []]] as [$user, $expected]) {
            $this->loginAs($user);
            $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
            $this->assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $names   = array_values(array_filter(['Created by seller', 'Deal of admin', 'Deal of seller'], static fn (string $name): bool => str_contains($content, $name)));
            $this->assertSame($expected, $names, (string) $user->getUserIdentifier());
            // The graph counts the same deals
            $this->assertSame([] !== $expected, str_contains($content, sprintf('Lead; %dx', count($expected))), (string) $user->getUserIdentifier());
        }
    }

    public function testScheduledReportHasOnlyDealsItsAuthorMaySee(): void
    {
        $seller  = $this->createUser('seller', self::OWN + self::REPORTS);
        $manager = $this->createUser('manager', self::OTHERS + self::REPORTS);
        $guest   = $this->createUser('guest', self::REPORTS);
        $gone    = $this->createUser('gone', self::OTHERS + self::REPORTS);
        $gone->setIsPublished(false);
        $this->createThreeDeals($seller);
        $all = ['Created by seller', 'Deal of admin', 'Deal of seller'];

        // Nobody is logged in when a cron job makes the reports, all of them in one process
        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        foreach ([[$manager, $all], [$seller, ['Created by seller', 'Deal of seller']], [$guest, []], [$gone, []], [$this->getAdmin(), $all], [null, []]] as [$author, $expected]) {
            $report = $this->createReport(ReportSubscriber::DEALS, ['d.name']);
            $report->setCreatedBy($author);
            $names = array_column($this->getRows($report), 'deal_name');
            sort($names);
            $this->assertSame($expected, $names, (string) $author?->getUserIdentifier());
        }

        // The user was deleted
        $report = $this->createReport(ReportSubscriber::DEALS, ['d.name']);
        $report->setCreatedBy(999999);
        $this->assertSame([], $this->getRows($report));
    }

    public function testChangingTheOwnerOfAScheduledReportShowsNoOtherDeals(): void
    {
        $edit    = ['report:reports' => ['viewown', 'viewother', 'create', 'editown', 'editother']];
        $seller  = $this->createUser('seller', self::OWN + $edit);
        $manager = $this->createUser('manager', self::OTHERS + $edit);
        $admin   = $this->getAdmin();
        $this->createThreeDeals($seller);
        $own = ['Created by seller', 'Deal of seller'];
        $all = ['Created by seller', 'Deal of admin', 'Deal of seller'];

        $ofSeller = $this->createReport(ReportSubscriber::DEALS, ['d.name']);
        $ofAdmin  = $this->createReport(ReportSubscriber::DEALS, ['d.name']);
        foreach ([[$ofSeller, $seller], [$ofAdmin, $admin]] as [$report, $owner]) {
            $report->setCreatedBy($owner);
            $this->em->persist($report);
        }
        $this->em->flush();
        $this->assertSame($own, $this->getScheduledNames($ofSeller));
        $this->assertSame($all, $this->getScheduledNames($ofAdmin));

        // The seller chooses the administrator as the owner, and nothing else
        $this->loginAs($seller);
        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/edit/'.$ofSeller->getId());
        $form    = $crawler->selectButton('Save')->form();
        $form['report[createdBy]']->setValue((string) $admin->getId());
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $saved = $this->em->find(Report::class, $ofSeller->getId());
        $this->assertSame($admin->getId(), $saved->getCreatedBy());
        $this->assertSame($own, $this->getScheduledNames($saved));

        // Mautic doesn't notice a change of the owner alone, and wouldn't record who made it
        $this->loginAs($seller);
        $saved->setModifiedBy(null);
        $saved->resetChanges();
        $this->getReportModel()->saveEntity($saved);
        $this->assertSame($seller->getId(), $saved->getModifiedBy());

        // The seller has the report of the administrator sent to them
        $this->loginAs($seller);
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/reports/schedule/'.$ofAdmin->getId().'/now');
        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $sent = $this->em->find(Report::class, $ofAdmin->getId());
        $this->assertSame('seller@example.com', $sent->getToAddress());
        $this->assertSame($own, $this->getScheduledNames($sent));

        // Somebody who may see all deals can change it without a loss
        $sent->setModifiedBy($manager);
        $this->assertSame($all, $this->getScheduledNames($sent));
        // Two people with only their own deals have none in common
        $sent->setCreatedBy($this->createUser('other', self::OWN + $edit));
        $sent->setModifiedBy($seller);
        $this->assertSame([], $this->getScheduledNames($sent));
    }

    public function testWidgetOfAnotherUserIsNotTakenFromTheCache(): void
    {
        $seller  = $this->createUser('seller', self::OWN + self::REPORTS);
        $manager = $this->createUser('manager', self::OTHERS + self::REPORTS);
        $this->createThreeDeals($seller);
        $report = $this->createReport(ReportSubscriber::DEALS, ['d.name'], [], [], [], [DealGraphs::BY_STAGE]);
        $this->getReportModel()->saveEntity($report);

        $widgets = [];
        foreach ([$manager, $seller] as $user) {
            $widget = new Widget();
            $widget->setName('Deals by stage');
            $widget->setType('report');
            $widget->setWidth(50);
            $widget->setHeight(330);
            $widget->setParams(['graph' => $report->getId().':'.DealGraphs::BY_STAGE]);
            $widget->setCreatedBy($user);
            $this->em->persist($widget);
            $widgets[] = $widget;
        }
        $this->em->flush();

        foreach ([[$manager, 0, 3], [$seller, 1, 2], [$manager, 0, 3]] as [$user, $i, $count]) {
            $this->loginAs($user);
            $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/dashboard/widget/'.$widgets[$i]->getId());
            $this->assertResponseIsSuccessful();
            $html = json_decode((string) $this->client->getResponse()->getContent(), true)['widgetHtml'];
            $this->assertStringContainsString(sprintf('Lead; %dx', $count), $html, (string) $user->getUserIdentifier());
        }
    }

    public function testAmountsInDifferentCurrenciesGetTheirOwnRows(): void
    {
        $pipeline = $this->createPipeline();
        $this->createDeal('A', $pipeline, 'Lead', null, '100', 'EUR');
        $this->createDeal('B', $pipeline, 'Lead', null, '200', 'EUR');
        $this->createDeal('C', $pipeline, 'Lead', null, '1000', 'PLN');
        $this->em->flush();
        $sum = [['column' => 'd.amount', 'function' => 'SUM']];

        $report = $this->createReport(ReportSubscriber::DEALS, ['s.name'], [], ['s.name'], $sum);
        $this->getReportModel()->saveEntity($report);
        $this->assertSame(['s.name', 'd.currency'], $report->getColumns());
        $this->assertSame(['s.name', 'd.currency'], $report->getGroupBy());
        $sums = array_column($this->getRows($report), 'SUM d.amount', 'deal_currency');
        ksort($sums);
        $this->assertSame(['EUR' => '300.00', 'PLN' => '1000.00'], $sums);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
        $this->assertCount(1, $crawler->filter('#report-currencies'), 'The row "Totals" of Mautic adds everything up');

        // One currency, so nothing to warn about
        $report = $this->createReport(ReportSubscriber::DEALS, ['s.name'], [self::filter('d.currency', 'eq', 'EUR')], ['s.name'], $sum);
        $this->getReportModel()->saveEntity($report);
        $this->assertSame(['s.name'], $report->getGroupBy());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#report-currencies'));

        // The reader of this one can clear the filter
        $report = $this->createReport(ReportSubscriber::DEALS, ['s.name'], [['dynamic' => 1] + self::filter('d.currency', 'eq', 'EUR')], ['s.name'], $sum);
        $this->getReportModel()->saveEntity($report);
        $this->assertSame(['s.name', 'd.currency'], $report->getGroupBy());

        // Counting needs no currency
        $report = $this->createReport(ReportSubscriber::DEALS, ['s.name'], [], ['s.name'], [['column' => 'd.amount', 'function' => 'COUNT']]);
        $this->getReportModel()->saveEntity($report);
        $this->assertSame(['s.name'], $report->getGroupBy());
    }

    public function testColumnCanBeChosenAndAddedUp(): void
    {
        $this->createDeal('A', $this->createPipeline(), 'Lead', null, '100');
        $this->em->flush();
        $sum = [['column' => 'd.amount', 'function' => 'SUM']];

        foreach ([['s.name', 'd.amount'], ['d.amount']] as $columns) {
            $report = $this->createReport(ReportSubscriber::DEALS, $columns, [], ['s.name'], $sum);
            $this->getReportModel()->saveEntity($report);
            $this->assertSame(['s.name', 'd.currency'], $report->getColumns());
            $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString('100', $crawler->filter('#reportTable')->text());
        }

        // Without groups Mautic adds nothing up, so the column stays
        $report = $this->createReport(ReportSubscriber::DEALS, ['d.name', 'd.amount'], [], [], $sum);
        $this->getReportModel()->saveEntity($report);
        $this->assertSame(['d.name', 'd.amount'], $report->getColumns());
        $this->assertSame([], $report->getGroupBy());
        $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
        $this->assertResponseIsSuccessful();
    }

    public function testGraphs(): void
    {
        $sales  = $this->createPipeline();
        $reason = new LostReason();
        $reason->setName('Price');
        $this->em->persist($reason);
        foreach ([['Won', '100', 'EUR'], ['Won', '200', 'EUR'], ['Won', '1000', 'PLN'], ['Lost', '50', 'EUR'], ['Lost', '60', 'EUR']] as $i => [$stage, $amount, $currency]) {
            $deal = $this->createDeal('Deal '.$i, $sales, $stage, null, $amount, $currency);
            $deal->setClosedAt(new \DateTime());
            $deal->setLostReason(3 === $i ? $reason : null);
        }
        $this->createDeal('Partner', $this->createPipeline('Partners'));
        $this->em->flush();

        $closed = $this->getGraphs($this->createReport(ReportSubscriber::CLOSED, ['d.name'], [], [], [], array_keys(DealGraphs::OF_CLOSED)));
        $this->assertSame(['EUR' => 300.0, 'PLN' => 1000.0], self::sumLines($closed[DealGraphs::WON_VALUE]));
        $this->assertSame(['Won' => 3.0, 'Lost' => 2.0], self::sumLines($closed[DealGraphs::WON_AND_LOST]));
        $this->assertSame(['No reason given; 1x, 50%', 'Price; 1x, 50%'], $closed[DealGraphs::BY_LOST_REASON]['data']['labels']);

        $all = $this->getGraphs($this->createReport(ReportSubscriber::DEALS, ['d.name'], [], [], [], array_keys(DealGraphs::OF_ALL)));
        $this->assertSame(['Deals' => 6.0], self::sumLines($all[DealGraphs::CREATED]));
        $this->assertSame(['Partners > Lead', 'Sales > Won', 'Sales > Lost'], array_map(static fn (string $label): string => explode(';', $label)[0], $all[DealGraphs::BY_STAGE]['data']['labels']));

        // Also for a report with filters and groups, and one without deals
        $grouped = $this->createReport(ReportSubscriber::CLOSED, ['d.source'], [self::filter('d.currency', 'eq', 'PLN')], ['d.source'], [['column' => 'd.amount', 'function' => 'SUM']], array_keys(DealGraphs::OF_CLOSED));
        $this->assertSame(['PLN' => 1000.0], self::sumLines($this->getGraphs($grouped)[DealGraphs::WON_VALUE]));
        $empty = $this->createReport(ReportSubscriber::CLOSED, ['d.name'], [self::filter('d.name', 'eq', 'No such deal')], [], [], array_keys(DealGraphs::OF_CLOSED));
        $this->assertSame(['No currency' => 0.0], self::sumLines($this->getGraphs($empty)[DealGraphs::WON_VALUE]));
    }

    public function testNewReportOffersDeals(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/new');
        $this->assertResponseIsSuccessful();

        $this->assertSame('Deals', trim($crawler->filter('option[value="'.ReportSubscriber::DEALS.'"]')->text()));
        $this->assertSame('Stage changes of deals', trim($crawler->filter('option[value="'.ReportSubscriber::STAGE_CHANGES.'"]')->text()));
        $this->assertSame('Won and lost deals', trim($crawler->filter('option[value="'.ReportSubscriber::CLOSED.'"]')->text()));
    }

    public function testStageChanges(): void
    {
        $sales = $this->createPipeline();
        $admin = $this->getAdmin();
        $deal  = $this->createDeal('Website', $sales, 'Won', $admin, '100');
        $other = $this->createDeal('Shop', $sales, 'Proposal', null, '200');
        // Created long ago, moved now
        $deal->setDateAdded(new \DateTime('-1 year'));
        $this->em->flush();
        $this->move($deal, 'Lead', 'Proposal', '2026-05-01 09:00', '2026-05-11 08:00', $admin);
        $this->move($deal, 'Proposal', 'Won', '2026-05-11 08:00', '2026-05-15 08:00', null, 'Spring offer');
        $this->move($other, 'Lead', 'Proposal', null, '2026-05-20 08:00');
        $this->move($other, 'Proposal', 'Lead', '2026-05-20 08:00', '2026-07-01 08:00');
        $this->em->flush();
        $name = $admin->getFirstName().' '.$admin->getLastName();

        $columns = ['d.name', 'sc.from_stage', 'sc.to_stage', 'sc.days', 'sc.moved_by', 's.name'];
        $all     = [
            ['Website', 'Lead', 'Proposal', '10', $name, 'Won'],
            ['Website', 'Proposal', 'Won', '4', 'Campaign: Spring offer', 'Won'],
            ['Shop', 'Lead', 'Proposal', '', 'Automatically', 'Proposal'],
        ];
        $this->assertSame($all, $this->getMoves($columns), 'By the day of the move, so without the one in July');
        $this->assertSame([$all[0]], $this->getMoves($columns, [self::filter('sc.days', 'gt', '9')]));
        $this->assertSame([$all[2]], $this->getMoves($columns, [self::filter('sc.days', 'empty', '')]));
        $this->assertSame([$all[1]], $this->getMoves($columns, [self::filter('sc.moved_by', 'startsWith', 'Campaign')]));
        $this->assertSame([$all[1]], $this->getMoves($columns, [self::filter('sc.to_stage_id', 'eq', (string) $this->stage($sales, 'Won')->getId())]));

        // How long deals wait in a stage. The order must not split the groups.
        $average = $this->createReport(ReportSubscriber::STAGE_CHANGES, ['sc.from_stage', 'sc.days'], [], ['sc.from_stage'], [['column' => 'sc.days', 'function' => 'AVG'], ['column' => 'd.id', 'function' => 'COUNT']]);
        $average->setTableOrder([['column' => 'sc.from_stage', 'direction' => 'ASC']]);
        $this->assertSame([['Lead', 10.0, 2], ['Proposal', 4.0, 1]], array_map(static fn (array $row): array => [$row['move_from_stage'], (float) $row['AVG sc.days'], (int) $row['COUNT d.id']], $this->getRows($average, '2026-05-01', '2026-05-31')));
    }

    public function testStageChangesKeepDeletedStages(): void
    {
        $sales = $this->createPipeline();
        $deal  = $this->createDeal('Website', $sales, 'Won');
        $this->em->flush();
        $this->move($deal, 'Lead', 'Proposal', null, '2026-05-11 08:00');
        $this->move($deal, 'Proposal', 'Won', null, '2026-05-15 08:00');
        $this->em->flush();

        $lead     = $this->stage($sales, 'Lead');
        $proposal = $this->stage($sales, 'Proposal');
        $lead->setName('New lead');
        $this->em->persist($lead);
        $sales->removeStage($proposal);
        $this->em->remove($proposal);
        $this->em->flush();

        $columns = ['sc.from_stage', 'sc.to_stage'];
        $this->assertSame([['New lead', 'Proposal'], ['Proposal', 'Won']], $this->getMoves($columns));
        $this->assertSame([['Proposal', 'Won']], $this->getMoves($columns, [self::filter('sc.from_stage_id', 'empty', '')]));
    }

    public function testStageChangesOnlyOfDealsTheReaderMaySee(): void
    {
        $seller = $this->createUser('seller', self::OWN + self::REPORTS);
        $guest  = $this->createUser('guest', self::REPORTS);
        $this->createThreeDeals($seller);
        foreach ($this->em->getRepository(Deal::class)->findAll() as $deal) {
            // By the seller, also the deal that isn't theirs any more
            $this->move($deal, 'Lead', 'Proposal', null, 'now', $seller);
        }
        $this->em->flush();
        $report = $this->createReport(ReportSubscriber::STAGE_CHANGES, ['d.name', 'sc.to_stage']);
        $this->getReportModel()->saveEntity($report);

        foreach ([[$seller, ['Created by seller', 'Deal of seller']], [$guest, []]] as [$user, $expected]) {
            $this->loginAs($user);
            $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
            $this->assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertSame($expected, array_values(array_filter(['Created by seller', 'Deal of admin', 'Deal of seller'], static fn (string $name): bool => str_contains($content, $name))));
        }

        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        foreach ([[$seller, 2], [$guest, 0], [$this->getAdmin(), 3], [null, 0]] as [$author, $count]) {
            $scheduled = $this->createReport(ReportSubscriber::STAGE_CHANGES, ['d.name']);
            $scheduled->setCreatedBy($author);
            $this->assertCount($count, $this->getRows($scheduled), (string) $author?->getUserIdentifier());
        }
    }

    private function move(Deal $deal, string $from, string $to, ?string $since, string $on, ?User $user = null, ?string $campaign = null): void
    {
        $pipeline = $deal->getPipeline();
        $change   = new DealStageChange($deal, $this->stage($pipeline, $from), $this->stage($pipeline, $to), new \DateTime($on), $user, $campaign);
        (new \ReflectionProperty($change, 'fromSince'))->setValue($change, null === $since ? null : new \DateTime($since));
        $this->em->persist($change);
    }

    /**
     * The moves in May 2026, the oldest first.
     *
     * @param string[]                         $columns
     * @param array<int, array<string, mixed>> $filters
     *
     * @return array<int, array<int, string|null>>
     */
    private function getMoves(array $columns, array $filters = []): array
    {
        $report = $this->createReport(ReportSubscriber::STAGE_CHANGES, $columns, $filters);
        $report->setTableOrder([['column' => 'sc.changed_at', 'direction' => 'ASC']]);

        return array_map(array_values(...), $this->getRows($report, '2026-05-01', '2026-05-31'));
    }

    /**
     * One of the seller, one created by the seller without an owner, and one of the administrator.
     */
    private function createThreeDeals(User $seller): void
    {
        $pipeline = $this->createPipeline();
        $admin    = $this->getAdmin();
        $this->createDeal('Deal of seller', $pipeline, 'Lead', $seller, null, 'EUR', $admin);
        $this->createDeal('Created by seller', $pipeline, 'Lead', null, null, 'EUR', $seller);
        $this->createDeal('Deal of admin', $pipeline, 'Lead', $admin, null, 'EUR', $seller);
        $this->em->flush();
    }

    private function createField(string $type): DealField
    {
        $field = new DealField();
        $field->setLabel('Field '.$type);
        $field->setAlias('field_'.$type);
        $field->setType($type);
        $field->setProperties('select' === $type ? 'Inbound|Outbound' : null);
        $field->setIsPublished(true);
        $this->em->persist($field);

        return $field;
    }

    private function setField(Deal $deal, DealField $field, string $text): void
    {
        $value = new DealFieldValue();
        $value->setDeal($deal);
        $value->setField($field);
        $value->setValue($text);
        $this->em->persist($value);
    }

    /**
     * @param string[]                          $columns
     * @param array<int, array<string, mixed>>  $filters
     * @param string[]                          $groupBy
     * @param array<int, array<string, string>> $aggregators
     * @param string[]                          $graphs
     */
    private function createReport(string $source, array $columns, array $filters = [], array $groupBy = [], array $aggregators = [], array $graphs = []): Report
    {
        $report = new Report();
        $report->setName('Report');
        $report->setSource($source);
        $report->setColumns($columns);
        $report->setFilters($filters);
        $report->setGroupBy($groupBy);
        $report->setAggregators($aggregators);
        $report->setGraphs($graphs);

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private static function filter(string $column, string $condition, string $value): array
    {
        return ['column' => $column, 'glue' => 'and', 'dynamic' => null, 'condition' => $condition, 'value' => $value];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getRows(Report $report, string $from = '-30 days', string $to = 'now'): array
    {
        return $this->getReportModel()->getReportData($report, null, ['dateFrom' => new \DateTime($from), 'dateTo' => new \DateTime($to), 'ignoreGraphData' => true])['data'];
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     *
     * @return string[]
     */
    private function getNames(array $filters, string $source = ReportSubscriber::DEALS): array
    {
        $names = array_column($this->getRows($this->createReport($source, ['d.name'], $filters)), 'deal_name');
        sort($names);

        return $names;
    }

    /**
     * The deals in a report made by a cron job, where nobody is logged in.
     *
     * @return string[]
     */
    private function getScheduledNames(Report $report): array
    {
        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $names = array_column($this->getRows($report), 'deal_name');
        sort($names);

        return $names;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getGraphs(Report $report): array
    {
        $graphs = $this->getReportModel()->getReportData($report, null, ['dateFrom' => new \DateTime('-30 days'), 'dateTo' => new \DateTime()])['graphs'];

        return array_map(static fn (array $graph): array => $graph['data'], $graphs);
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return array<string, float>
     */
    private static function sumLines(array $graph): array
    {
        return array_map(static fn (array $values): float => (float) array_sum($values), array_column($graph['datasets'], 'data', 'label'));
    }

    private function getAdmin(): User
    {
        return $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
    }

    private function getReportModel(): ReportModel
    {
        return static::getContainer()->get(ReportModel::class);
    }
}
