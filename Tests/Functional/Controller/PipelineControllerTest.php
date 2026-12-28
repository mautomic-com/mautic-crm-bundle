<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class PipelineControllerTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    public function testIndexActionReturns200(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testIndexActionContainsPipelineName(): void
    {
        $pipeline = new Pipeline();
        $pipeline->setName('Test Sales Pipeline');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('Test Sales Pipeline', $this->client->getResponse()->getContent());
    }

    public function testNewActionReturns200(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines/new');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testNewActionContainsForm(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines/new');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertGreaterThan(0, $crawler->filter('form[name="pipeline"]')->count(), 'Pipeline form should exist');
    }

    public function testEditActionReturns200(): void
    {
        $pipeline = new Pipeline();
        $pipeline->setName('Edit Me');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines/edit/'.$pipeline->getId());
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testViewActionReturns200(): void
    {
        $pipeline = new Pipeline();
        $pipeline->setName('View Me');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines/view/'.$pipeline->getId());
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testViewNonExistentPipelineShowsNotFound(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/mautomic/pipelines/view/999999');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testAPipelineAndAStageWithDealsStay(): void
    {
        $pipeline = $this->createPipeline();
        $empty    = $this->createPipeline('Empty');
        $this->createDeal('Website', $pipeline, 'Proposal');
        $this->em->flush();
        $id = $pipeline->getId();

        $this->client->request('POST', '/s/mautomic/pipelines/delete/'.$id);
        $this->assertStringContainsString('Sales can\'t be deleted, because it has deals', (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', '/s/mautomic/pipelines/batchDelete?ids='.json_encode([$id, $empty->getId()]));
        $this->assertSame(['Sales'], array_map(static fn (Pipeline $left): ?string => $left->getName(), $this->em->getRepository(Pipeline::class)->findAll()));

        // The rows of the form are numbered with the IDs of the stages, once they are read from the database
        $this->em->clear();
        $form   = $this->client->request('GET', '/s/mautomic/pipelines/edit/'.$id)->filter('form[name=pipeline]')->form();
        $values = $form->getPhpValues();
        $values['pipeline']['stages'] = array_filter($values['pipeline']['stages'], static fn (array $stage): bool => 'Proposal' !== $stage['name']);
        $page = $this->client->request('POST', $form->getUri(), $values);
        $this->assertStringContainsString('Stage Proposal has deals (1)', $page->filter('#pipeline-stages-error')->text());

        $this->em->clear();
        $values['pipeline']['stages'] = array_filter($form->getPhpValues()['pipeline']['stages'], static fn (array $stage): bool => 'Lead' !== $stage['name']);
        $this->client->request('POST', $form->getUri(), $values);
        $this->em->clear();
        $this->assertCount(3, $this->em->find(Pipeline::class, $id)?->getStages());
    }

    public function testThereIsOneDefaultPipeline(): void
    {
        $first = $this->createPipeline('First');
        $first->setIsDefault(true);
        $second = $this->createPipeline('Second');
        $this->em->flush();

        $form = $this->client->request('GET', '/s/mautomic/pipelines/edit/'.$second->getId())->filter('form[name=pipeline]')->form();
        $this->client->request('POST', $form->getUri(), array_replace_recursive($form->getPhpValues(), ['pipeline' => ['isDefault' => '1']]));
        $this->em->clear();
        $this->assertSame([$second->getId()], array_map(static fn (Pipeline $pipeline): ?int => $pipeline->getId(), $this->em->getRepository(Pipeline::class)->findBy(['isDefault' => true])));

        $this->assertStringContainsString('Second', $this->client->request('GET', '/s/mautomic/deals/new')->filter('#deal_pipeline option[selected]')->text());
    }
}
