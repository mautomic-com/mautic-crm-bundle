<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Api;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Response;

class DealApiControllerTest extends MauticMysqlTestCase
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

    public function testDealCrudWorkflow(): void
    {
        $payload = [
            'name'        => 'Acme Corp Deal',
            'amount'      => '50000.00',
            'currency'    => 'USD',
            'pipeline'    => $this->pipelineId,
            'stage'       => $this->stageId,
            'isPublished' => true,
        ];

        $this->client->request('POST', '/api/mautomic/deals/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_CREATED, $clientResponse->getStatusCode(), $clientResponse->getContent());
        $this->assertArrayHasKey('deal', $response);

        $dealId = $response['deal']['id'];
        $this->assertGreaterThan(0, $dealId);
        $this->assertSame('Acme Corp Deal', $response['deal']['name']);

        $editPayload = ['name' => 'Acme Corp Deal (Updated)', 'amount' => '75000.00'];
        $this->client->request('PATCH', "/api/mautomic/deals/{$dealId}/edit", $editPayload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_OK, $clientResponse->getStatusCode(), $clientResponse->getContent());
        $this->assertSame($dealId, $response['deal']['id']);
        $this->assertSame('Acme Corp Deal (Updated)', $response['deal']['name']);

        $this->client->request('GET', "/api/mautomic/deals/{$dealId}");
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertSame($dealId, $response['deal']['id']);
        $this->assertSame('Acme Corp Deal (Updated)', $response['deal']['name']);

        $this->client->request('DELETE', "/api/mautomic/deals/{$dealId}/delete");
        $clientResponse = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $clientResponse->getStatusCode(), $clientResponse->getContent());

        $this->client->request('GET', "/api/mautomic/deals/{$dealId}");
        $clientResponse = $this->client->getResponse();
        $this->assertSame(Response::HTTP_NOT_FOUND, $clientResponse->getStatusCode());
    }

    public function testListDeals(): void
    {
        $this->client->request('POST', '/api/mautomic/deals/new', [
            'name'        => 'Deal Alpha',
            'pipeline'    => $this->pipelineId,
            'stage'       => $this->stageId,
            'isPublished' => true,
        ]);
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());

        $this->client->request('POST', '/api/mautomic/deals/new', [
            'name'        => 'Deal Beta',
            'pipeline'    => $this->pipelineId,
            'stage'       => $this->stageId,
            'isPublished' => true,
        ]);
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());

        $this->client->request('GET', '/api/mautomic/deals');
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertSame(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertArrayHasKey('mautomic_deals', $response);
        $this->assertGreaterThanOrEqual(2, count($response['mautomic_deals']));
    }

    public function testContactIsThePrimaryContact(): void
    {
        $marta  = $this->createContact('Marta');
        $tom    = $this->createContact('Tom');
        $dealId = $this->sendDeal('POST', 'new', ['name' => 'Deal', 'pipeline' => $this->pipelineId, 'stage' => $this->stageId, 'contact' => $marta->getId()])['id'];
        $this->assertSame([$marta->getId()], $this->peopleIds($dealId));

        $deal = $this->sendDeal('PATCH', $dealId.'/edit', ['contact' => $tom->getId()]);
        $this->assertSame((int) $tom->getId(), (int) $deal['contact']['id']);
        $this->assertSame([$tom->getId(), $marta->getId()], $this->peopleIds($dealId), 'The previous contact stays on the deal.');

        $deal = $this->sendDeal('PATCH', $dealId.'/edit', ['name' => 'Renamed']);
        $this->assertSame((int) $tom->getId(), (int) $deal['contact']['id']);
        $this->assertSame([$tom->getId(), $marta->getId()], $this->peopleIds($dealId));
    }

    public function testClearingContact(): void
    {
        $marta  = $this->createContact('Marta');
        $tom    = $this->createContact('Tom');
        $dealId = $this->sendDeal('POST', 'new', ['name' => 'Deal', 'pipeline' => $this->pipelineId, 'stage' => $this->stageId, 'contact' => $marta->getId()])['id'];

        $this->sendDeal('PATCH', $dealId.'/edit', ['contact' => '']);
        $this->assertSame([], $this->peopleIds($dealId));

        $this->sendDeal('PATCH', $dealId.'/edit', ['contact' => $marta->getId()]);
        $this->sendDeal('PATCH', $dealId.'/edit', ['contact' => $tom->getId()]);
        $this->client->request('PATCH', "/api/mautomic/deals/{$dealId}/edit", ['contact' => '']);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), 'Others remain, so there has to be a primary contact.');
        $this->assertSame([$tom->getId(), $marta->getId()], $this->peopleIds($dealId));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function sendDeal(string $method, string $path, array $payload): array
    {
        $this->client->request($method, '/api/mautomic/deals/'.$path, $payload);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['deal'];
    }

    private function createContact(string $firstname): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstname);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    /**
     * @return array<int|string|null> contact IDs, the primary contact first
     */
    private function peopleIds(int $dealId): array
    {
        $this->em->clear();
        $deal = $this->em->find(Deal::class, $dealId);
        $this->assertInstanceOf(Deal::class, $deal);

        return array_map(static fn (DealContact $person) => $person->getContact()->getId(), $deal->getPeople());
    }

    public function testCustomFieldsAreCheckedBeforeTheDealIsSaved(): void
    {
        foreach (['seats' => 'number', 'signed' => 'date', 'vip' => 'boolean'] as $alias => $type) {
            $field = new DealField();
            $field->setLabel(ucfirst($alias));
            $field->setAlias($alias);
            $field->setType($type);
            $field->setIsPublished(true);
            $this->em->persist($field);
        }
        $this->em->flush();

        $send = function (array $payload): int {
            $this->client->request('POST', '/api/mautomic/deals/new', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload));

            return $this->client->getResponse()->getStatusCode();
        };

        $this->assertSame(Response::HTTP_BAD_REQUEST, $send(['name' => 'Wrong', 'customFields' => ['seats' => 'a lot']]));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $send(['name' => 'Wrong', 'owner' => 9999]));
        $this->assertCount(0, $this->em->getRepository(Deal::class)->findBy(['name' => 'Wrong']));

        $this->assertSame(Response::HTTP_CREATED, $send(['name' => 'Right', 'customFields' => ['seats' => 5, 'signed' => '2027-01-31', 'vip' => true]]));
        $deal = json_decode((string) $this->client->getResponse()->getContent(), true)['deal'];
        $this->assertEquals(['seats' => '5', 'signed' => '2027-01-31', 'vip' => '1'], $deal['customFieldValues'] ?? $deal['customFields'] ?? null);

        $changed = $this->sendDeal('PATCH', $deal['id'].'/edit', ['customFields' => ['seats' => 6]]);
        $this->assertEquals(['seats' => '6', 'signed' => '2027-01-31', 'vip' => '1'], $changed['customFieldValues'] ?? $changed['customFields'] ?? null);
    }
}
