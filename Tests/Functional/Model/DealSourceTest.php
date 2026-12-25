<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\UtmTag;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use Symfony\Component\DomCrawler\Crawler;

class DealSourceTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    private Pipeline $pipeline;

    private Lead $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pipeline = $this->createPipeline();
        $this->contact  = $this->createContact('Marta');
        $this->addTags('google', 'cpc', '-3 days');
        $this->addTags('newsletter', 'email', '-1 day');
        $this->addTags(null, null, '-1 hour');
        $this->em->flush();
    }

    public function testTheCampaignThatCreatedTheDealComesFirst(): void
    {
        $deal = $this->newDeal();
        static::getContainer()->get(DealModel::class)->saveByCampaign($deal, 'Spring webinar');

        $this->assertSame('Spring webinar (campaign)', $deal->getSource());
    }

    public function testLatestTagsOfThePrimaryContact(): void
    {
        $deal = $this->newDeal();
        static::getContainer()->get(DealModel::class)->saveEntity($deal);

        $this->assertSame('newsletter / email', $deal->getSource());
    }

    public function testNothingIsKnown(): void
    {
        $deal = $this->newDeal()->setContact(null);
        static::getContainer()->get(DealModel::class)->saveEntity($deal);
        $this->assertNull($deal->getSource());

        // The contact came later, so its tags say nothing about the deal
        $deal->setContact($this->contact);
        static::getContainer()->get(DealModel::class)->saveEntity($deal);
        $this->assertNull($deal->getSource());

        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertSame('Unknown', $page->filter('#deal-source td')->text());
    }

    public function testASourceEnteredByHandStays(): void
    {
        $deal = $this->newDeal()->setSource('Trade fair');
        static::getContainer()->get(DealModel::class)->saveEntity($deal);
        $this->assertSame('Trade fair', $deal->getSource());

        foreach (['Partner', ''] as $source) {
            $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$deal->getId())->filter('form[name="deal"]')->form();
            $form['deal[source]'] = $source;
            $this->client->submit($form);
            $this->assertResponseIsSuccessful();
            $this->em->refresh($deal);
            $this->assertSame($source ?: null, $deal->getSource());
        }
    }

    public function testListCanBeFilteredBySource(): void
    {
        $this->createDeal('From partner', $this->pipeline)->setSource('Partner');
        $this->createDeal('Nobody knows', $this->pipeline);
        $this->em->flush();

        $page = $this->client->request('GET', '/s/mautomic/deals?source=Partner');
        $this->assertStringContainsString('From partner', $page->filter('#dealTable')->text());
        $this->assertStringNotContainsString('Nobody knows', $page->filter('#dealTable')->text());
        $this->assertStringContainsString('Source: Partner', $page->filter('.crm-filters__chip')->text());

        $page = $this->client->request('GET', '/s/mautomic/deals?source=-');
        $this->assertStringContainsString('Nobody knows', $page->filter('#dealTable')->text());
        $this->assertStringNotContainsString('From partner', $page->filter('#dealTable')->text());
        $this->assertStringContainsString('Source: Unknown', $page->filter('.crm-filters__chip')->text());
    }

    public function testApi(): void
    {
        $this->client->request('POST', '/api/mautomic/deals/new', [
            'name'     => 'API',
            'pipeline' => $this->pipeline->getId(),
            'stage'    => $this->stage($this->pipeline, 'Lead')->getId(),
            'source'   => 'Partner',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $deal = json_decode((string) $this->client->getResponse()->getContent(), true)['deal'];
        $this->assertSame('Partner', $deal['source']);

        $this->client->request('PATCH', '/api/mautomic/deals/'.$deal['id'].'/edit', ['name' => 'Renamed']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('Partner', json_decode((string) $this->client->getResponse()->getContent(), true)['deal']['source']);
    }

    public function testDashboardShowsWonDealsAndTheTotalAddsUp(): void
    {
        foreach ([['100', 'google / cpc'], ['250', 'google / cpc'], ['200', 'Spring webinar (campaign)'], ['50', null]] as [$amount, $source]) {
            $this->createDeal('Won', $this->pipeline, 'Won', null, $amount)->setSource($source)->setClosedAt(new \DateTime());
        }
        $this->createDeal('Long ago', $this->pipeline, 'Won', null, '900')->setClosedAt(new \DateTime('-2 years'));
        $this->createDeal('Open', $this->pipeline, 'Lead', null, '900');
        $this->em->flush();

        $card = $this->client->request('GET', '/s/mautomic/dashboard')->filter('#won-by-source');

        $this->assertSame(['google / cpc 2 deals 350 EUR', 'Spring webinar (campaign) 1 deal 200 EUR', 'Unknown 1 deal 50 EUR'], $card->filter('dt')->each(
            static fn (Crawler $source): string => $source->innerText().' '.$source->filter('small')->text().' '.$source->nextAll()->first()->text()
        ));
        $this->assertSame('Total: 4 deals, 600 EUR', $card->filter('.crm-bars__total')->text());
    }

    private function newDeal(): Deal
    {
        $deal = new Deal();
        $deal->setName('Website');
        $deal->setPipeline($this->pipeline);
        $deal->setStage($this->stage($this->pipeline, 'Lead'));
        $deal->setContact($this->contact);

        return $deal;
    }

    private function addTags(?string $source, ?string $medium, string $date): void
    {
        $tags = new UtmTag();
        $tags->setLead($this->contact);
        $tags->setUtmSource($source);
        $tags->setUtmMedium($medium);
        $tags->setDateAdded(new \DateTime($date));
        $this->em->persist($tags);
    }
}
