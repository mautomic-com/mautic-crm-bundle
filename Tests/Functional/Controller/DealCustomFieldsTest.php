<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class DealCustomFieldsTest extends MauticMysqlTestCase
{
    public function testDealFormIncludesCustomFields(): void
    {
        $this->createDealField('Contract Number', 'contract_number', 'text');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('cf_contract_number', $content);
    }

    public function testDealSavesCustomFieldValues(): void
    {
        $field    = $this->createDealField('Contract Number', 'contract_number', 'text');
        $pipeline = $this->createPipelineWithStage();
        $stage    = $pipeline->getStages()->first();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new');
        $form    = $crawler->selectButton('Save')->form([
            'deal[name]'                => 'Custom Fields Deal',
            'deal[pipeline]'            => $pipeline->getId(),
            'deal[stage]'               => $stage->getId(),
            'deal[cf_contract_number]'  => 'C-12345',
        ]);

        $this->client->submit($form);

        $deal = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Custom Fields Deal']);
        $this->assertNotNull($deal);

        $value = $this->em->getRepository(DealFieldValue::class)->findOneBy([
            'deal'  => $deal->getId(),
            'field' => $field->getId(),
        ]);
        $this->assertNotNull($value);
        $this->assertSame('C-12345', $value->getValue());
    }

    public function testDealEditPreloadsCustomFieldValues(): void
    {
        $field    = $this->createDealField('Contract Number', 'contract_number', 'text');
        $pipeline = $this->createPipelineWithStage();
        $stage    = $pipeline->getStages()->first();

        $deal = new Deal();
        $deal->setName('Preload Deal');
        $deal->setPipeline($pipeline);
        $deal->setStage($stage);
        $deal->setIsPublished(true);
        $this->em->persist($deal);
        $this->em->flush();

        $fieldValue = new DealFieldValue();
        $fieldValue->setDeal($deal);
        $fieldValue->setField($field);
        $fieldValue->setValue('C-99999');
        $this->em->persist($fieldValue);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/edit/'.$deal->getId());
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('C-99999', $content);
    }

    public function testDealDetailShowsCustomFields(): void
    {
        $field    = $this->createDealField('Contract Number', 'contract_number', 'text');
        $pipeline = $this->createPipelineWithStage();
        $stage    = $pipeline->getStages()->first();

        $deal = new Deal();
        $deal->setName('Detail View Deal');
        $deal->setPipeline($pipeline);
        $deal->setStage($stage);
        $deal->setIsPublished(true);
        $this->em->persist($deal);
        $this->em->flush();

        $fieldValue = new DealFieldValue();
        $fieldValue->setDeal($deal);
        $fieldValue->setField($field);
        $fieldValue->setValue('C-77777');
        $this->em->persist($fieldValue);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Contract Number', $content);
        $this->assertStringContainsString('C-77777', $content);
    }

    private function createDealField(string $label, string $alias, string $type, ?string $options = null): DealField
    {
        $field = new DealField();
        $field->setLabel($label);
        $field->setAlias($alias);
        $field->setType($type);
        $field->setProperties($options);
        $field->setIsPublished(true);
        $this->em->persist($field);
        $this->em->flush();

        return $field;
    }

    private function createPipelineWithStage(): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName('Test Pipeline');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        $stage = new Stage();
        $stage->setName('Qualification');
        $stage->setPipeline($pipeline);
        $stage->setOrder(1);
        $stage->setProbability(25);
        $stage->setType('open');
        $this->em->persist($stage);

        $pipeline->addStage($stage);
        $this->em->flush();

        return $pipeline;
    }

    public function testDatesAndNumbersCanBeEditedAgain(): void
    {
        foreach (['date' => 'signed', 'number' => 'seats', 'text' => 'code'] as $type => $alias) {
            $this->createDealField(ucfirst($alias), $alias, $type);
        }
        $pipeline = $this->createPipelineWithStage();

        $form = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new')->selectButton('Save')->form([
            'deal[name]'     => 'Fields',
            'deal[pipeline]' => $pipeline->getId(),
            'deal[stage]'    => $pipeline->getStages()->first()->getId(),
            'deal[cf_seats]' => '12.5',
        ]);
        $this->client->submit($form);
        $deal = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Fields']);
        $edit = '/s/mautomic/deals/edit/'.$deal->getId();

        $form = $this->client->request(Request::METHOD_GET, $edit)->selectButton('Save')->form();
        $this->assertSame(['12.5', ''], [$form['deal[cf_seats]']->getValue(), $form['deal[cf_signed]']->getValue()]);
        $form['deal[cf_signed]']->setValue('2027-01-31');
        $form['deal[cf_code]']->setValue('C-1');

        // Apply shows the form again, with everything that was saved
        $values                    = $form->getPhpValues();
        $values['deal']['buttons'] = ['apply' => ''];
        $page                      = $this->client->request(Request::METHOD_POST, $form->getUri(), $values);
        $this->assertResponseIsSuccessful();
        $form = $page->selectButton('Save')->form();
        $this->assertSame(['12.5', '2027-01-31', 'C-1'], [$form['deal[cf_seats]']->getValue(), $form['deal[cf_signed]']->getValue(), $form['deal[cf_code]']->getValue()]);
        $this->client->submit($form);

        $values = [];
        foreach ($this->em->getRepository(DealFieldValue::class)->findBy(['deal' => $deal->getId()]) as $value) {
            $values[(string) $value->getField()?->getAlias()] = $value->getValue();
        }
        $this->assertEquals(['seats' => '12.5', 'signed' => '2027-01-31', 'code' => 'C-1'], $values);

        // Saved by an older version, which kept whatever was typed
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX."mautomic_deal_field_values SET value = '12,5 or so'");
        $this->client->request(Request::METHOD_GET, $edit);
        $this->assertResponseIsSuccessful();
    }

    public function testAnOldOptionStaysOnTheDeal(): void
    {
        $field = $this->createDealField('Plan', 'plan', 'select', 'Basic|R&D');
        $deal  = $this->createDealWithValue($field, 'Basic');
        $this->setField($field, 'select', 'Starter|R&D');
        $edit = '/s/mautomic/deals/edit/'.$deal->getId();

        $page = $this->client->request(Request::METHOD_GET, $edit);
        $this->assertSame('Basic (no longer on the list)', $page->filter('#deal_cf_plan option[selected]')->text());
        $this->client->submit($page->selectButton('Save')->form());
        $this->assertSame('Basic', $this->getValue($deal, $field));

        // Another one can be chosen, and then the old one is gone
        $form = $this->client->request(Request::METHOD_GET, $edit)->selectButton('Save')->form();
        $form['deal[cf_plan]']->setValue('R&D');
        $this->client->submit($form);
        $this->assertSame('R&D', $this->getValue($deal, $field));
        $page = $this->client->request(Request::METHOD_GET, $edit);
        $this->assertSame(['', 'Starter', 'R&D'], $page->filter('#deal_cf_plan option')->extract(['value']));

        // It can still be cleared
        $form = $page->selectButton('Save')->form();
        $form['deal[cf_plan]']->setValue('');
        $this->client->submit($form);
        $this->assertSame('', $this->getValue($deal, $field));
    }

    public function testAValueOfAnotherTypeIsNotErased(): void
    {
        $field = $this->createDealField('Seats', 'seats', 'text');
        $deal  = $this->createDealWithValue($field, "about\ntwenty");
        $edit  = '/s/mautomic/deals/edit/'.$deal->getId();

        foreach (['text', 'number', 'date', 'boolean', 'select'] as $type) {
            $this->setField($field, $type, 'One|Two');
            $page = $this->client->request(Request::METHOD_GET, $edit);
            $this->assertStringContainsString('The saved value “about twenty” doesn\'t fit this field any more.', $page->filter('#deal_cf_seats_help')->text(), $type);
            $this->client->submit($page->selectButton('Save')->form());
            $this->assertSame("about\ntwenty", $this->getValue($deal, $field), $type);
        }

        $this->setField($field, 'number');
        $form = $this->client->request(Request::METHOD_GET, $edit)->selectButton('Save')->form();
        $form['deal[cf_seats]']->setValue('20');
        $this->client->submit($form);
        $this->assertSame('20', $this->getValue($deal, $field));
        $this->assertCount(0, $this->client->request(Request::METHOD_GET, $edit)->filter('#deal_cf_seats_help'));
    }

    public function testARequiredFieldMustBeFilledIn(): void
    {
        $code   = $this->createDealField('Code', 'code', 'text');
        $deal   = $this->createDealWithValue($code, 'C-1');
        $signed = $this->createDealField('Signed', 'signed', 'boolean');
        foreach ([$code, $signed] as $field) {
            $field = $this->em->find(DealField::class, $field->getId());
            $field->setIsRequired(true);
            $this->em->persist($field);
        }
        $this->em->flush();
        $edit = '/s/mautomic/deals/edit/'.$deal->getId();

        $form = $this->client->request(Request::METHOD_GET, $edit)->selectButton('Save')->form();
        $form['deal[name]']->setValue('Changed');
        $form['deal[cf_code]']->setValue('');
        $page = $this->client->submit($form);
        $this->assertStringContainsString('Fill in this field.', $page->filter('.has-error')->eq(0)->text());
        $this->assertStringContainsString('Choose Yes or No.', $page->filter('.has-error')->eq(1)->text());
        $this->assertSame('With value', $this->connection->fetchOne('SELECT name FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals WHERE id = ?', [$deal->getId()]));
        $this->assertSame('C-1', $this->getValue($deal, $code));

        // "No" is an answer, too
        $form = $page->selectButton('Save')->form();
        $form['deal[cf_code]']->setValue('C-2');
        $form['deal[cf_signed]']->setValue('0');
        $page = $this->client->submit($form);
        $this->assertSame(['C-2', '0'], [$this->getValue($deal, $code), $this->getValue($deal, $signed)]);

        $page = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertStringContainsString('Signed No', $page->filter('#deal-about')->text());
    }

    public function testADealWithoutARequiredValueCanStillBeMoved(): void
    {
        $code = $this->createDealField('Code', 'code', 'text');
        $deal = $this->createDealWithValue($code, '');
        $code = $this->em->find(DealField::class, $code->getId());
        $code->setIsRequired(true);
        $this->em->persist($code);
        $this->em->flush();

        $this->client->request(Request::METHOD_POST, '/s/mautomic/deals/'.$deal->getId().'/stage', ['stageId' => $deal->getStage()->getId()]);
        $this->assertResponseIsSuccessful();
    }

    private function createDealWithValue(DealField $field, string $text): Deal
    {
        $pipeline = $this->createPipelineWithStage();
        $deal     = new Deal();
        $deal->setName('With value');
        $deal->setPipeline($pipeline);
        $deal->setStage($pipeline->getStages()->first());
        $deal->setIsPublished(true);
        $value = new DealFieldValue();
        $value->setDeal($deal);
        $value->setField($field);
        $value->setValue($text);
        $this->em->persist($deal);
        $this->em->persist($value);
        $this->em->flush();

        return $deal;
    }

    private function setField(DealField $field, string $type, string $options = ''): void
    {
        $field = $this->em->find(DealField::class, $field->getId());
        $field->setType($type);
        $field->setProperties($options);
        $this->em->persist($field);
        $this->em->flush();
    }

    /**
     * @phpstan-impure
     */
    private function getValue(Deal $deal, DealField $field): ?string
    {
        $value = $this->connection->fetchOne('SELECT value FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deal_field_values WHERE deal_id = ? AND field_id = ?', [$deal->getId(), $field->getId()]);

        return false === $value ? null : $value;
    }
}
