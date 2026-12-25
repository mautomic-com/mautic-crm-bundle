<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;

class DealExportTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private Pipeline $pipeline;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pipeline = $this->createPipeline();
    }

    public function testWholeRow(): void
    {
        $company = $this->createCompany('Żółw, "Ślimak" & Co');
        $contact = $this->createContact('Marta');
        $contact->setEmail('marta@example.com');
        $other   = $this->createContact('Tom');
        $other->setEmail('tom@example.com');
        $deal = $this->createDeal('=1+1', $this->pipeline, 'Proposal', null, '1200.50');
        $deal->setCompany($company)->setContact($contact)->setSource('google / cpc')->setCloseDate(new \DateTime('2027-01-31'));
        $deal->setDescription('<p>Two&nbsp;options</p>');
        $this->em->persist(new DealContact($deal, $other, DealContact::ROLE_FINANCE));
        $this->addField($deal, 'Discount', 'number', '-5');
        $this->addField($deal, 'Region', 'text', '-North');
        $this->em->flush();
        $this->em->clear();

        $rows = $this->export([], ['id', 'name', 'stage', 'amount', 'close_date', 'company', 'people', 'source', 'description', 'cf_discount', 'cf_region', 'wrong']);

        $this->assertSame([
            ['Mautic deal ID', 'Deal Name', 'Stage', 'Amount', 'Currency', 'Expected Close Date', 'Company', 'Primary contact', 'Primary contact email', 'Other people', 'Source', 'Description', 'Discount', 'Region'],
            [(string) $deal->getId(), "'=1+1", 'Proposal', '1200.5', 'EUR', '2027-01-31', 'Żółw, "Ślimak" & Co', 'Marta', 'marta@example.com', 'Tom <tom@example.com>', 'google / cpc', "Two\u{a0}options", '-5', "'-North"],
        ], $rows);

        $this->assertSame([['Amount', 'Currency'], ['1200,5', 'EUR']], $this->export([], ['amount'], 'semicolon'));
    }

    public function testExactlyTheListIsExported(): void
    {
        foreach (['Website A' => 'Lead', 'Website B' => 'Proposal', 'Shop' => 'Lead', 'Website C' => 'Won'] as $name => $stage) {
            $this->createDeal($name, $this->pipeline, $stage);
        }
        $this->em->flush();

        $this->client->request('GET', '/s/mautomic/deals?status=open&search=Website');
        $page = $this->client->request('GET', '/s/mautomic/deals/export?status=open');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Export 2 deals', $page->filter('#app-content')->text());
        $this->assertSame('The list as it was', $page->filter('#deal-export-view option[selected]')->text());
        $this->assertStringContainsString('search=Website', (string) $page->filter('#deal-export-form')->attr('action'));

        $this->assertSame([['Deal Name'], ['Website A'], ['Website B']], $this->export(['status' => 'open'], ['name']));
        $this->assertSame([['Deal Name'], ['Shop'], ['Website A'], ['Website B']], $this->export(['status' => 'open', 'search' => ''], ['name']));
    }

    public function testManyDeals(): void
    {
        for ($i = 0; $i < 450; ++$i) {
            $this->createDeal(sprintf('Deal %03d', $i), $this->pipeline);
        }
        $this->em->flush();

        $names = array_column($this->export([], ['name']), 0);
        $this->assertCount(451, $names);
        $this->assertCount(451, array_unique($names));
        $this->assertSame('Deal 449', end($names));
    }

    public function testOnlyOwnDealsAndOnlyWithThePermission(): void
    {
        $seller = $this->createUser('seller', self::OWN + ['mautomic_crm:export' => ['enable']]);
        $other  = $this->createUser('other', self::OWN);
        $this->createDeal('Mine', $this->pipeline, 'Lead', $seller)->setContact($this->createContact('Marta')->setEmail('marta@example.com'));
        $this->createDeal('Not mine', $this->pipeline);
        $this->em->flush();

        $this->loginAs($seller);
        $this->assertCount(1, $this->client->request('GET', '/s/mautomic/deals')->filter('#deal-export'));
        $this->assertSame([['Deal Name', 'Primary contact', 'Primary contact email', 'Other people'], ['Mine', 'Marta', '', '']], $this->export([], ['name', 'people']), 'This user has no access to contacts.');

        $this->loginAs($other);
        $this->assertCount(0, $this->client->request('GET', '/s/mautomic/deals')->filter('#deal-export'));
        foreach (['GET' => 'export', 'POST' => 'export/csv'] as $method => $path) {
            $this->client->request($method, '/s/mautomic/deals/'.$path);
            $this->assertResponseStatusCodeSame(403);
        }
    }

    /**
     * @param array<string, string> $query
     * @param string[]              $columns
     *
     * @return list<string[]>
     */
    private function export(array $query, array $columns, string $separator = 'comma'): array
    {
        $this->client->request('POST', '/s/mautomic/deals/export/csv?'.http_build_query($query), ['columns' => $columns, 'separator' => $separator]);
        $this->assertResponseIsSuccessful();
        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        return array_map(
            static fn (string $line): array => str_getcsv($line, 'comma' === $separator ? ',' : ';', '"', ''),
            explode("\r\n", rtrim(substr($csv, 3)))
        );
    }

    private function addField(Deal $deal, string $label, string $type, string $value): void
    {
        $field = new DealField();
        $field->setLabel($label);
        $field->setAlias(strtolower($label));
        $field->setType($type);
        $field->setIsPublished(true);
        $this->em->persist($field);

        $fieldValue = new DealFieldValue();
        $fieldValue->setDeal($deal);
        $fieldValue->setField($field);
        $fieldValue->setValue($value);
        $this->em->persist($fieldValue);
    }
}
