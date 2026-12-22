<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignContact;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class CampaignSegmentIntegrationTest extends MauticMysqlTestCase
{
    public function testCreateDealActionAvailableInCampaignBuilder(): void
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $event = new CampaignBuilderEvent($translator);
        $dispatcher->dispatch($event, CampaignEvents::CAMPAIGN_ON_BUILD);

        $actions = $event->getActions();
        $this->assertArrayHasKey('deal.create', $actions);
        $this->assertArrayNotHasKey('deal.update_stage', $actions);
    }

    public function testOldDecisionIsNoLongerRegistered(): void
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $event = new CampaignBuilderEvent($translator);
        $dispatcher->dispatch($event, CampaignEvents::CAMPAIGN_ON_BUILD);

        $decisions = $event->getDecisions();
        $this->assertArrayNotHasKey('deal.stage_changed', $decisions);
    }

    public function testDealSegmentFiltersAvailable(): void
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);

        $event = new SegmentDictionaryGenerationEvent();
        $dispatcher->dispatch($event, LeadEvents::SEGMENT_DICTIONARY_ON_GENERATE);

        $translations = $event->getTranslations();

        $this->assertArrayHasKey('deal_pipeline', $translations);
        $this->assertArrayHasKey('deal_stage', $translations);
        $this->assertArrayHasKey('deal_amount', $translations);

        $this->assertSame('mautomic_deals', $translations['deal_pipeline']['foreign_table']);
        $this->assertSame('contact_id', $translations['deal_pipeline']['foreign_table_field']);
        $this->assertSame('pipeline_id', $translations['deal_pipeline']['field']);

        $this->assertSame('stage_id', $translations['deal_stage']['field']);
        $this->assertSame('amount', $translations['deal_amount']['field']);
    }

    public function testStageChangeEndpointStillWorks(): void
    {
        $pipeline = $this->createPipelineWithStages();
        $stages   = $pipeline->getStages()->toArray();
        $contact  = $this->createContact();
        $deal     = $this->createDeal($pipeline, $stages[0], $contact);

        $this->em->clear();

        $newStageId = $stages[1]->getId();
        $this->client->request('POST', '/s/mautomic/deals/'.$deal->getId().'/stage', [
            'stageId' => $newStageId,
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        $updatedDeal = $this->em->find(Deal::class, $deal->getId());
        $this->assertNotNull($updatedDeal);
        $this->assertSame($newStageId, $updatedDeal->getStage()->getId());
    }

    public function testCampaignCreatesDealAtChosenStage(): void
    {
        $pipeline = $this->createPipelineWithStages();
        $proposal = $this->getStage($pipeline, 'Proposal');
        $contact  = $this->createContact();

        $this->runCreateDealCampaign($contact, [
            'name'     => 'Deal - {contactfield=firstname} {contactfield=lastname}',
            'amount'   => '1500',
            'currency' => 'EUR',
            'pipeline' => $pipeline->getId(),
            'stage'    => $proposal->getId(),
        ]);

        $deal = $this->getOnlyDeal();
        $this->assertSame('Deal - Test Contact', $deal->getName());
        $this->assertSame($contact->getId(), $deal->getContact()?->getId());
        $this->assertSame($pipeline->getId(), $deal->getPipeline()?->getId());
        $this->assertSame('Proposal', $deal->getStage()?->getName());
        $this->assertSame(1500.0, (float) $deal->getAmount());
        $this->assertSame('EUR', $deal->getCurrency());
    }

    public function testCampaignCreatesDealAtFirstStageByDefault(): void
    {
        $pipeline = $this->createPipelineWithStages();

        $this->runCreateDealCampaign($this->createContact(), ['name' => 'Default stage', 'pipeline' => $pipeline->getId()]);

        $this->assertSame('Qualification', $this->getOnlyDeal()->getStage()?->getName());
    }

    public function testCampaignIgnoresStageOfAnotherPipeline(): void
    {
        $pipeline = $this->createPipelineWithStages();
        $other    = $this->createPipelineWithStages('Other Pipeline');

        $this->runCreateDealCampaign($this->createContact(), [
            'name'     => 'Foreign stage',
            'pipeline' => $pipeline->getId(),
            'stage'    => $this->getStage($other, 'Proposal')->getId(),
        ]);

        $deal = $this->getOnlyDeal();
        $this->assertSame($pipeline->getId(), $deal->getPipeline()?->getId());
        $this->assertSame($this->getStage($pipeline, 'Qualification')->getId(), $deal->getStage()?->getId());
    }

    public function testNewDealFormKeepsChosenStage(): void
    {
        $pipeline = $this->createPipelineWithStages();
        $proposal = $this->getStage($pipeline, 'Proposal');

        $crawler = $this->client->request('GET', '/s/mautomic/deals/new');
        $form    = $crawler->filter('form[name=deal]')->form();
        $form['deal[name]']->setValue('Form deal');
        $form['deal[pipeline]']->setValue((string) $pipeline->getId());
        $form['deal[stage]']->setValue((string) $proposal->getId());
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertSame('Proposal', $this->getOnlyDeal()->getStage()?->getName());
    }

    public function testSegmentFilterFormListsPipelinesAndStages(): void
    {
        $pipeline = $this->createPipelineWithStages('Sales');
        $other    = $this->createPipelineWithStages('Partners');
        $hidden   = $this->createPipelineWithStages('Hidden');
        $hidden->setIsPublished(false);
        $this->em->persist($hidden);
        $this->em->flush();

        $this->assertSame(
            [
                'Partners'             => (string) $other->getId(),
                'Sales'                => (string) $pipeline->getId(),
                'Hidden (unpublished)' => (string) $hidden->getId(),
            ],
            $this->getSegmentFilterOptions('deal_pipeline')
        );

        // Stage names repeat between pipelines, so each option names its pipeline.
        $stages = $this->getSegmentFilterOptions('deal_stage');
        $this->assertSame([
            'Partners > Qualification',
            'Partners > Proposal',
            'Partners > Closed Won',
            'Sales > Qualification',
            'Sales > Proposal',
            'Sales > Closed Won',
            'Hidden > Qualification (unpublished)',
            'Hidden > Proposal (unpublished)',
            'Hidden > Closed Won (unpublished)',
        ], array_keys($stages));
        $this->assertSame((string) $this->getStage($pipeline, 'Proposal')->getId(), $stages['Sales > Proposal']);
    }

    /**
     * Contacts: "match" has a deal in Sales at Proposal worth 5000, with "match-second" as another person on it,
     * "other" has one in Partners at Qualification worth 100, "none" has no deal.
     *
     * @param string|string[] $value
     * @param string[]        $expected
     */
    #[DataProvider('dealFilterProvider')]
    public function testSegmentContainsContactsMatchingDealFilter(string $field, string $type, string $operator, string|array $value, array $expected): void
    {
        $sales    = $this->createPipelineWithStages('Sales');
        $partners = $this->createPipelineWithStages('Partners');
        $events   = $this->createPipelineWithStages('Events');
        $match    = $this->createContact('match@example.com');
        $other    = $this->createContact('other@example.com');
        $third    = $this->createContact('third@example.com');
        $this->createContact('none@example.com');
        $deal = $this->createDeal($sales, $this->getStage($sales, 'Proposal'), $match, '5000');
        $deal->addPerson($this->createContact('match-second@example.com'), DealContact::ROLE_CHAMPION);
        $this->em->persist($deal);
        $this->em->flush();
        $this->createDeal($partners, $this->getStage($partners, 'Qualification'), $other, '100');
        $this->createDeal($events, $this->getStage($events, 'Qualification'), $third, '200');

        $ids = [
            'sales'                  => (string) $sales->getId(),
            'partners'               => (string) $partners->getId(),
            'sales_proposal'         => (string) $this->getStage($sales, 'Proposal')->getId(),
            'partners_qualification' => (string) $this->getStage($partners, 'Qualification')->getId(),
        ];
        $toId  = static fn (string $name): string => $ids[$name] ?? $name;
        $value = \is_array($value) ? array_map($toId, $value) : $toId($value);

        $segmentId = $this->createSegment($field, $type, $operator, '' === $value ? null : $value);

        $this->assertEqualsCanonicalizing($expected, $this->rebuildSegment($segmentId));
    }

    /**
     * @return iterable<string, array{string, string, string, string|string[], string[]}>
     */
    public static function dealFilterProvider(): iterable
    {
        $match = 'match@example.com';
        $second = 'match-second@example.com';
        $other = 'other@example.com';
        $third = 'third@example.com';
        $none  = 'none@example.com';

        yield 'in pipeline' => ['deal_pipeline', 'select', '=', 'sales', [$match, $second]];
        yield 'not in pipeline' => ['deal_pipeline', 'select', '!=', 'sales', [$other, $third, $none]];
        yield 'in any of two pipelines' => ['deal_pipeline', 'select', 'in', ['sales', 'partners'], [$match, $second, $other]];
        yield 'in neither of two pipelines' => ['deal_pipeline', 'select', '!in', ['sales', 'partners'], [$third, $none]];
        yield 'has any deal' => ['deal_pipeline', 'select', '!empty', '', [$match, $second, $other, $third]];
        yield 'has no deal' => ['deal_pipeline', 'select', 'empty', '', [$none]];
        yield 'at stage' => ['deal_stage', 'select', '=', 'sales_proposal', [$match, $second]];
        yield 'at any of two stages' => ['deal_stage', 'select', 'in', ['sales_proposal', 'partners_qualification'], [$match, $second, $other]];
        yield 'at neither of two stages' => ['deal_stage', 'select', '!in', ['sales_proposal', 'partners_qualification'], [$third, $none]];
        yield 'amount above' => ['deal_amount', 'number', 'gt', '1000', [$match, $second]];
        yield 'amount equal' => ['deal_amount', 'number', '=', '100', [$other]];
        yield 'amount not equal' => ['deal_amount', 'number', '!=', '5000', [$other, $third, $none]];
        yield 'amount matching a pattern' => ['deal_amount', 'number', 'regexp', '^5', [$match, $second]];
        yield 'amount not matching a pattern' => ['deal_amount', 'number', '!regexp', '^5', [$other, $third]];
        yield 'amount like' => ['deal_amount', 'text', 'startsWith', '50', [$match, $second]];
        yield 'amount not like' => ['deal_amount', 'text', '!like', '50%', [$other, $third, $none]];
    }

    public function testContactLeavesSegmentWhenDealMovesToAnotherStage(): void
    {
        $pipeline  = $this->createPipelineWithStages();
        $deal      = $this->createDeal($pipeline, $this->getStage($pipeline, 'Proposal'), $this->createContact());
        $wonId     = $this->getStage($pipeline, 'Closed Won')->getId();
        $segmentId = $this->createSegment('deal_stage', 'select', '=', (string) $this->getStage($pipeline, 'Proposal')->getId());

        $this->assertSame(['campaign-test@example.com'], $this->rebuildSegment($segmentId));

        $this->client->request('POST', '/s/mautomic/deals/'.$deal->getId().'/stage', ['stageId' => $wonId]);
        $this->assertResponseIsSuccessful();

        $this->assertSame([], $this->rebuildSegment($segmentId));
    }

    public function testSavingSegmentKeepsPipelineUnpublishedLater(): void
    {
        $this->createPipelineWithStages('Sales');
        $oldId     = $this->createPipelineWithStages('Old')->getId();
        $segmentId = $this->createSegment('deal_pipeline', 'select', '=', (string) $oldId);

        $old = $this->em->find(Pipeline::class, $oldId);
        $this->assertNotNull($old);
        $old->setIsPublished(false);
        $this->em->persist($old);
        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request('GET', '/s/segments/edit/'.$segmentId);
        $this->client->submit($crawler->filter('form[name=leadlist]')->form());
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $filters = $this->em->find(LeadList::class, $segmentId)?->getFilters();
        $this->assertSame($oldId, (int) ($filters[0]['properties']['filter'] ?? 0));
    }

    /**
     * @param string|string[]|null $value
     */
    private function createSegment(string $field, string $type, string $operator, string|array|null $value): int
    {
        $segment = new LeadList();
        $segment->setName('Deal segment');
        $segment->setPublicName('Deal segment');
        $segment->setAlias('deal-segment');
        $segment->setFilters([[
            'glue'       => 'and',
            'object'     => 'lead',
            'field'      => $field,
            'type'       => $type,
            'operator'   => $operator,
            'properties' => ['filter' => $value],
        ]]);
        $this->em->persist($segment);
        $this->em->flush();
        $this->em->clear();

        return (int) $segment->getId();
    }

    /**
     * Rebuild the segment, as cron does.
     *
     * @return array<?string> e-mails of the contacts in it
     */
    private function rebuildSegment(int $segmentId): array
    {
        $this->testSymfonyCommand('mautic:segments:update', ['-i' => $segmentId]);
        $this->em->clear();

        return array_map(
            static fn (ListLead $member): ?string => $member->getLead()->getEmail(),
            $this->em->getRepository(ListLead::class)->findBy(['list' => $segmentId, 'manuallyRemoved' => false])
        );
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function runCreateDealCampaign(Lead $contact, array $properties): void
    {
        $campaign = new Campaign();
        $campaign->setName('Create deal campaign');
        $campaign->setIsPublished(true);
        $this->em->persist($campaign);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Create deal');
        $event->setType('deal.create');
        $event->setEventType(Event::TYPE_ACTION);
        $event->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $event->setProperties($properties);
        $event->setOrder(1);
        $this->em->persist($event);

        $member = new CampaignContact();
        $member->setCampaign($campaign);
        $member->setLead($contact);
        $member->setDateAdded(new \DateTime());
        $this->em->persist($member);

        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
    }

    private function getOnlyDeal(): Deal
    {
        $this->em->clear();
        $deals = $this->em->getRepository(Deal::class)->findAll();
        $this->assertCount(1, $deals);

        return $deals[0];
    }

    private function getStage(Pipeline $pipeline, string $name): Stage
    {
        $stage = $this->em->getRepository(Stage::class)->findOneBy(['pipeline' => $pipeline->getId(), 'name' => $name]);
        $this->assertInstanceOf(Stage::class, $stage);

        return $stage;
    }

    /**
     * The options Mautic's segment builder shows for a filter, as label => value.
     *
     * @return array<string, string>
     */
    private function getSegmentFilterOptions(string $field): array
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', '/s/ajax', [
            'action'      => 'lead:loadSegmentFilterForm',
            'fieldAlias'  => $field,
            'fieldObject' => 'lead',
            'operator'    => '=',
            'filterNum'   => 1,
        ]);
        $this->assertResponseIsSuccessful();

        $html    = json_decode((string) $this->client->getResponse()->getContent(), true)['viewParameters']['form'] ?? '';
        $options = [];
        foreach ((new \Symfony\Component\DomCrawler\Crawler($html))->filter('select[name*="[filter]"] option') as $option) {
            \assert($option instanceof \DOMElement);
            $options[trim($option->textContent)] = $option->getAttribute('value');
        }
        unset($options['']);

        return $options;
    }

    private function createContact(string $email = 'campaign-test@example.com'): Lead
    {
        $contact = new Lead();
        $contact->setFirstname('Test');
        $contact->setLastname('Contact');
        $contact->setEmail($email);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    private function createPipelineWithStages(string $name = 'Campaign Test Pipeline'): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName($name);
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        $stageData = [
            ['name' => 'Qualification', 'order' => 1, 'probability' => 25, 'type' => 'open'],
            ['name' => 'Proposal',      'order' => 2, 'probability' => 50, 'type' => 'open'],
            ['name' => 'Closed Won',    'order' => 3, 'probability' => 100, 'type' => 'won'],
        ];

        foreach ($stageData as $data) {
            $stage = new Stage();
            $stage->setName($data['name']);
            $stage->setPipeline($pipeline);
            $stage->setOrder($data['order']);
            $stage->setProbability($data['probability']);
            $stage->setType($data['type']);
            $this->em->persist($stage);
            $pipeline->addStage($stage);
        }

        $this->em->flush();

        return $pipeline;
    }

    private function createDeal(Pipeline $pipeline, Stage $stage, Lead $contact, ?string $amount = null): Deal
    {
        $deal = new Deal();
        $deal->setName('Campaign Test Deal');
        $deal->setPipeline($pipeline);
        $deal->setStage($stage);
        $deal->setContact($contact);
        $deal->setAmount($amount);
        $deal->setIsPublished(true);
        $this->em->persist($deal);
        $this->em->flush();

        return $deal;
    }
}
