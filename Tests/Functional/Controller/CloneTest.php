<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;

class CloneTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    public function testCloneOfADealKeepsPeopleAndCustomFields(): void
    {
        $deal = $this->createDeal('Website', $this->createPipeline(), 'Won', null, '1200');
        $deal->setContact($this->createContact('Marta'));
        $deal->setClosedAt(new \DateTime('-1 year'));
        $this->em->persist(new DealContact($deal, $this->createContact('Tom'), DealContact::ROLE_FINANCE));

        $field = new DealField();
        $field->setLabel('Region');
        $field->setAlias('region');
        $field->setType('text');
        $field->setIsPublished(true);
        $this->em->persist($field);
        $value = new DealFieldValue();
        $value->setDeal($deal);
        $value->setField($field);
        $value->setValue('North');
        $this->em->persist($value);
        $this->em->flush();
        $id = (int) $deal->getId();
        $this->em->clear();

        $page = $this->client->request('GET', '/s/mautomic/deals/clone/'.$id);
        $this->assertResponseIsSuccessful();
        $form = $page->filter('form[name="deal"]')->form();
        $this->assertSame('Website', $form['deal[name]']->getValue());
        $this->assertSame('North', $form['deal[cf_region]']->getValue());

        $form['deal[name]'] = 'Website again';
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $this->assertSame('Website', $this->em->find(Deal::class, $id)->getName());
        $clone = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Website again']);
        $this->assertNotNull($clone);
        $this->assertNotSame($id, $clone->getId());
        $this->assertEqualsWithDelta(time(), $clone->getClosedAt()->getTimestamp(), 60, 'It was won now, not when the original was.');
        $roles = [];
        foreach ($clone->getPeople() as $person) {
            $roles[$person->getContact()->getFirstname()] = $person->getRole();
        }
        ksort($roles);
        $this->assertSame(['Marta' => null, 'Tom' => DealContact::ROLE_FINANCE], $roles);
        $this->assertSame(['region' => 'North'], static::getContainer()->get(DealFieldValueRepository::class)->getValuesForDeal((int) $clone->getId()));
        $this->assertCount(2, $this->em->getRepository(DealContact::class)->findBy(['deal' => $id]), 'The original keeps its people.');
    }

    public function testCloneOfAPipelineHasItsOwnStages(): void
    {
        $pipeline = $this->createPipeline();
        $pipeline->setIsDefault(true);
        $this->em->flush();
        $id = (int) $pipeline->getId();
        $this->em->clear();

        $form = $this->client->request('GET', '/s/mautomic/pipelines/clone/'.$id)->filter('form[name="pipeline"]')->form();
        $form['pipeline[name]'] = 'Renewals';
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $clone = $this->em->getRepository(Pipeline::class)->findOneBy(['name' => 'Renewals']);
        $this->assertNotNull($clone);
        $this->assertFalse($clone->getIsDefault());
        $this->assertCount(4, $clone->getStages());
        $this->assertCount(4, $this->em->getRepository(Stage::class)->findBy(['pipeline' => $id]));
    }
}
