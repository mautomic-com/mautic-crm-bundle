<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller\Api;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Response;

class DealApiCustomFieldsTest extends MauticMysqlTestCase
{
    private int $pipelineId;
    private int $stageId;

    protected function setUp(): void
    {
        parent::setUp();

        $pipeline = new Pipeline();
        $pipeline->setName('Test Pipeline');
        $pipeline->setIsPublished(true);

        $stage = new Stage();
        $stage->setName('Qualification');
        $stage->setOrder(1);
        $stage->setProbability(25);
        $stage->setType('open');
        $stage->setPipeline($pipeline);
        $pipeline->addStage($stage);

        $this->em->persist($pipeline);
        $this->em->persist($stage);
        $this->em->flush();

        $this->pipelineId = $pipeline->getId();
        $this->stageId    = $stage->getId();
    }

    public function testCreateDealWithCustomFields(): void
    {
        $field = new DealField();
        $field->setLabel('Contract Number');
        $field->setAlias('contract_number');
        $field->setType('text');
        $field->setIsPublished(true);
        $this->em->persist($field);
        $this->em->flush();

        $this->client->request('POST', '/api/mautomic/deals/new', [
            'name'         => 'API Custom Deal',
            'pipeline'     => $this->pipelineId,
            'stage'        => $this->stageId,
            'isPublished'  => true,
            'customFields' => [
                'contract_number' => 'C-API-001',
            ],
        ]);

        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_CREATED, $clientResponse->getStatusCode(), $clientResponse->getContent());
        $this->assertArrayHasKey('deal', $response);
        $this->assertArrayHasKey('customFieldValues', $response['deal']);
        $this->assertSame('C-API-001', $response['deal']['customFieldValues']['contract_number']);
    }

    public function testGetDealIncludesCustomFields(): void
    {
        $field = new DealField();
        $field->setLabel('Source');
        $field->setAlias('source');
        $field->setType('text');
        $field->setIsPublished(true);
        $this->em->persist($field);
        $this->em->flush();

        $this->client->request('POST', '/api/mautomic/deals/new', [
            'name'         => 'API Get Deal',
            'pipeline'     => $this->pipelineId,
            'stage'        => $this->stageId,
            'isPublished'  => true,
            'customFields' => [
                'source' => 'Referral',
            ],
        ]);

        $createResponse = json_decode($this->client->getResponse()->getContent(), true);
        $dealId         = $createResponse['deal']['id'];

        $this->client->request('GET', "/api/mautomic/deals/{$dealId}");
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertArrayHasKey('customFieldValues', $response['deal']);
        $this->assertSame('Referral', $response['deal']['customFieldValues']['source']);
    }

    public function testARequiredFieldIsNeededForANewDealOrWhenItIsSent(): void
    {
        $field = new DealField();
        $field->setLabel('Contract Number');
        $field->setAlias('contract_number');
        $field->setType('text');
        $field->setIsRequired(true);
        $field->setIsPublished(true);
        $this->em->persist($field);
        $this->em->flush();

        $deal = ['name' => 'Required', 'pipeline' => $this->pipelineId, 'stage' => $this->stageId];
        $this->send('POST', 'new', $deal, Response::HTTP_BAD_REQUEST);
        $created = $this->send('POST', 'new', $deal + ['customFields' => ['contract_number' => 'C-1']], Response::HTTP_CREATED);

        foreach (['PATCH', 'PUT'] as $method) {
            $changed = $this->send($method, $created['id'].'/edit', ['name' => 'By '.$method], Response::HTTP_OK);
            $this->assertSame(['By '.$method, 'C-1'], [$changed['name'], $changed['customFieldValues']['contract_number']]);
            $this->send($method, $created['id'].'/edit', ['name' => 'Empty', 'customFields' => ['contract_number' => '']], Response::HTTP_BAD_REQUEST);
        }
    }

    public function testANewDealGetsTheUsualCurrency(): void
    {
        $deal = ['name' => 'Currency', 'pipeline' => $this->pipelineId, 'stage' => $this->stageId];
        $this->assertSame('PLN', $this->send('POST', 'new', $deal + ['currency' => 'PLN'], Response::HTTP_CREATED)['currency']);
        $usual = $this->send('POST', 'new', $deal, Response::HTTP_CREATED);
        $this->assertSame('PLN', $usual['currency']);
        $this->assertSame('PLN', $this->send('PATCH', $usual['id'].'/edit', ['amount' => '5'], Response::HTTP_OK)['currency']);

        // Empty on purpose
        $this->assertNull($this->send('POST', 'new', $deal + ['currency' => ''], Response::HTTP_CREATED)['currency']);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $data, int $status): array
    {
        $this->client->request($method, '/api/mautomic/deals/'.$path, $data);
        $response = $this->client->getResponse();
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true)['deal'] ?? [];
    }
}
