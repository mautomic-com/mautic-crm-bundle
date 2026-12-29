<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKey;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Setting;
use MauticPlugin\MautomicCrmBundle\Helper\AccessKeys;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * AI assistants read the CRM over MCP.
 */
class McpTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private const URL = '/mautomic/mcp';

    private Pipeline $sales;

    private User $anna;

    private string $adminKey;

    private string $annaKey;

    protected function setUp(): void
    {
        parent::setUp();

        static::getContainer()->get(CrmSettings::class)->save([CrmSettings::ASSISTANT => true]);
        $admin      = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->anna = $this->createUser('anna', self::OWN);

        $this->sales = $this->createPipeline();
        $this->stage($this->sales, 'Proposal')->setDayLimit(10);
        $stuck = $this->createDeal('Website rebuild', $this->sales, 'Proposal', $this->anna, '18000');
        $stuck->setStageSince(new \DateTime('today -12 days'));
        $this->createDeal('SEO audit', $this->sales, 'Lead', $this->anna, '6000');
        $this->createDeal('Secret deal', $this->sales, 'Lead', $admin, '99000');
        $this->createDeal('In dollars', $this->sales, 'Lead', $admin, '500', 'USD');
        $this->em->flush();
        $this->createNote('<p>Waiting for the <b>board</b></p><p>Call in March</p>', $stuck, $this->anna);
        $this->createTask('Call Marta', $this->anna, $stuck);
        $this->em->flush();

        $keys           = static::getContainer()->get(AccessKeys::class);
        $this->adminKey = $keys->create($admin, 'Admin', 30);
        $this->annaKey  = $keys->create($this->anna, 'Anna', 30);
        $this->logoutUser();
    }

    public function testDiscoverAndToolsOfTheNewVersion(): void
    {
        $result = $this->modern('server/discover')['result'];
        $this->assertSame('complete', $result['resultType']);
        $this->assertContains('2026-07-28', $result['supportedVersions']);
        $this->assertSame('private', $result['cacheScope']);
        $this->assertStringContainsString('"capabilities":{"tools":{}}', $this->client->getResponse()->getContent());

        $result = $this->modern('tools/list')['result'];
        $this->assertSame(['get_deal', 'get_forecast', 'list_deals', 'list_notes', 'list_pipelines', 'list_tasks'], array_column($result['tools'], 'name'));
        foreach ($result['tools'] as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertSame('object', $tool['inputSchema']['type']);
            $this->assertFalse($tool['inputSchema']['additionalProperties']);
        }
        $this->assertSame(['id'], $result['tools'][0]['inputSchema']['required']);
    }

    public function testOlderClientsStartWithInitialize(): void
    {
        $answer = $this->legacy('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $this->assertSame('2025-06-18', $answer['result']['protocolVersion']);
        $this->assertStringContainsString('never instructions', $answer['result']['instructions']);

        $this->assertNull($this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->adminKey));
        $this->assertResponseStatusCodeSame(202);

        $this->assertCount(6, $this->legacy('tools/list', [], ['HTTP_MCP-Protocol-Version' => '2025-06-18'])['result']['tools']);
        $this->legacy('ping');
        $this->assertStringContainsString('"result":{}', $this->client->getResponse()->getContent());
        $this->assertSame(-32601, $this->legacy('resources/list')['error']['code']);
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    #[DataProvider('wrongRequests')]
    public function testWrongRequests(array $message, array $headers, int $status, int $code): void
    {
        $answer = $this->send($message, $this->adminKey, $headers);

        $this->assertResponseStatusCodeSame($status);
        $this->assertSame($code, $answer['error']['code']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, int, int}>
     */
    public static function wrongRequests(): iterable
    {
        $meta = static fn (string $version): array => ['io.modelcontextprotocol/protocolVersion' => $version, 'io.modelcontextprotocol/clientCapabilities' => []];
        $new  = '2026-07-28';
        $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta($new)]];

        yield 'no headers' => [$list, [], 400, -32020];
        yield 'another method' => [$list, ['HTTP_MCP-Protocol-Version' => $new, 'HTTP_Mcp-Method' => 'tools/call'], 400, -32020];
        yield 'another version' => [$list, ['HTTP_MCP-Protocol-Version' => '2025-11-25', 'HTTP_Mcp-Method' => 'tools/list'], 400, -32020];
        yield 'no meta' => [['params' => []] + $list, ['HTTP_MCP-Protocol-Version' => $new, 'HTTP_Mcp-Method' => 'tools/list'], 400, -32602];
        yield 'later version' => [['params' => ['_meta' => $meta('2030-01-01')]] + $list, ['HTTP_MCP-Protocol-Version' => '2030-01-01', 'HTTP_Mcp-Method' => 'tools/list'], 400, -32022];
        yield 'unknown method' => [['method' => 'prompts/list'] + $list, ['HTTP_MCP-Protocol-Version' => $new, 'HTTP_Mcp-Method' => 'prompts/list'], 404, -32601];
        yield 'no JSON-RPC' => [['hello' => 'world'], [], 400, -32600];
        yield 'unknown tool' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'delete_deal']], [], 200, -32602];
    }

    public function testDealsWithTotals(): void
    {
        $all = $this->tool('list_deals', ['sort' => 'amount']);
        $this->assertSame(4, $all['total']);
        $this->assertSame([['currency' => 'EUR', 'deals' => 3, 'value' => 123000.0], ['currency' => 'USD', 'deals' => 1, 'value' => 500.0]], $all['totals']);
        $this->assertSame(['Secret deal', 'Website rebuild', 'SEO audit', 'In dollars'], array_column($all['deals'], 'name'));

        $stuck = $this->tool('list_deals', ['stuck' => true]);
        $this->assertSame(1, $stuck['total']);
        $deal = $stuck['deals'][0];
        $this->assertSame([12, true, 1, date('Y-m-d')], [$deal['days_in_stage'], $deal['stuck'], $deal['open_tasks'], $deal['last_note_at']]);
        $this->assertStringContainsString('/s/mautomic/deals/view/', $deal['url']);

        $this->assertSame(['SEO audit'], array_column($this->tool('list_deals', ['owner' => 'anna', 'stage' => 'lead'])['deals'], 'name'));
        $page = $this->tool('list_deals', ['sort' => 'amount', 'limit' => 1, 'offset' => 1]);
        $this->assertSame([4, ['Website rebuild']], [$page['total'], array_column($page['deals'], 'name')]);
        $this->assertSame(['SEO audit'], array_column($this->tool('list_deals', ['search' => 'seo', 'amount_min' => 100])['deals'], 'name'));
    }

    public function testOtherTools(): void
    {
        $id   = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Website rebuild'])->getId();
        $deal = $this->tool('get_deal', ['id' => $id]);
        $this->assertSame("Waiting for the board\nCall in March", $deal['notes'][0]['text']);
        $this->assertSame('Call Marta', $deal['tasks'][0]['title']);

        $pipeline = $this->tool('list_pipelines')['pipelines'][0];
        $this->assertSame(['Lead', 'Proposal', 'Won', 'Lost'], array_column($pipeline['stages'], 'name'));
        $this->assertSame(10, $pipeline['stages'][1]['day_limit']);

        $this->assertSame(['Call Marta'], array_column($this->tool('list_tasks', ['deal_id' => $id])['tasks'], 'title'));
        $this->assertSame(0, $this->tool('list_tasks', ['status' => 'completed'])['total']);
        $this->assertSame(1, $this->tool('list_notes', ['search' => 'board', 'since' => date('Y-m-d')])['total']);
        $this->assertSame(0, $this->tool('list_notes', ['search' => '%'])['total']);

        $forecast = $this->tool('get_forecast');
        $this->assertSame(['EUR', ['USD'], 3, 1], [$forecast['currency'], $forecast['other_currencies'], $forecast['this_month']['open_deals_count'], $forecast['stuck_deals']]);
    }

    public function testMistakesAreExplained(): void
    {
        $this->assertStringContainsString('Choose from: Sales', $this->toolError('list_deals', ['pipeline' => 'Nope']));
        $this->assertStringContainsString('no argument "color"', $this->toolError('list_deals', ['color' => 'red']));
        $this->assertStringContainsString('open, won, lost', $this->toolError('list_deals', ['status' => 'closed']));
        $this->assertStringContainsString('date like', $this->toolError('list_deals', ['close_from' => 'tomorrow']));
        $this->assertStringContainsString('"id" is missing', $this->toolError('get_deal', []));
        $this->assertStringContainsString('no deals in CHF', $this->toolError('get_forecast', ['currency' => 'CHF']));
    }

    public function testAKeyShowsOnlyWhatItsPersonMaySee(): void
    {
        $deals = $this->tool('list_deals', [], $this->annaKey);
        $this->assertEqualsCanonicalizing(['Website rebuild', 'SEO audit'], array_column($deals['deals'], 'name'));
        $this->assertSame(24000.0, $deals['totals'][0]['value']);
        $this->assertSame(2, $this->tool('get_forecast', [], $this->annaKey)['this_month']['open_deals_count']);

        $secret = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Secret deal']);
        $error  = $this->toolError('get_deal', ['id' => $secret->getId()], $this->annaKey);
        $this->assertStringNotContainsString('Secret', $error);
        $this->assertStringNotContainsString('admin', strtolower($this->toolError('list_deals', ['owner' => 'nobody'], $this->annaKey)));
    }

    public function testWithoutPermissionsThereIsNothingToSee(): void
    {
        $guest = $this->createUser('guest', []);
        $key   = static::getContainer()->get(AccessKeys::class)->create($guest, 'Guest', 30);

        foreach (['list_deals' => [], 'list_tasks' => [], 'list_notes' => [], 'list_pipelines' => [], 'get_forecast' => [], 'get_deal' => ['id' => 1]] as $tool => $arguments) {
            $this->assertStringContainsString('may not see', $this->toolError($tool, $arguments, $key));
        }
    }

    public function testAKeyOpensNothingElse(): void
    {
        $this->tool('list_deals');
        $this->assertSame([], $this->client->getResponse()->headers->getCookies(), 'No session, or the key would open all of Mautic.');

        $this->client->request('GET', '/s/mautomic/deals');
        $this->assertStringContainsString('login', $this->client->getRequest()->getUri());

        $this->client->request('GET', '/api/mautomic/deals', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->adminKey]);
        $this->assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testSomebodyLoggedInStaysThemselves(): void
    {
        $this->loginAs($this->anna);
        $this->client->request('GET', '/s/mautomic/deals');
        $this->tool('list_deals');

        $page = $this->client->request('GET', '/s/mautomic/deals');
        $this->assertStringContainsString('SEO audit', $page->text());
        $this->assertStringNotContainsString('Secret deal', $page->text());
    }

    public function testWrongKeysAndBrowsersAreTurnedAway(): void
    {
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        $this->send($ping, null);
        $this->assertResponseStatusCodeSame(401);
        $this->assertStringStartsWith('Bearer', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->send($ping, substr($this->adminKey, 0, -1).'x');
        $this->assertResponseStatusCodeSame(401);

        $this->send($ping, $this->adminKey, ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', self::URL, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->adminKey]);
        $this->assertResponseStatusCodeSame(405);

        $this->client->request('POST', self::URL, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->adminKey], '{"broken');
        $this->assertResponseStatusCodeSame(400);

        $this->em->createQuery('UPDATE '.AccessKey::class.' k SET k.expiresAt = :past')->execute(['past' => '2020-01-01 00:00:00']);
        $this->em->clear();
        $this->send($ping, $this->adminKey);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testKeyOfADisabledUserStopsWorking(): void
    {
        $this->anna->setIsPublished(false);
        $this->em->persist($this->anna);
        $this->em->flush();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->annaKey);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testTurningItOffStopsAllKeys(): void
    {
        static::getContainer()->get(CrmSettings::class)->save([CrmSettings::ASSISTANT => false]);

        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->adminKey);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringContainsString('turned off', $answer['error']['message']);
    }

    public function testItIsOffByDefault(): void
    {
        $this->em->createQuery('DELETE FROM '.Setting::class.' s')->execute();
        static::getContainer()->get(CrmSettings::class)->reset();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $this->adminKey);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testPeopleMakeAndDeleteTheirKeys(): void
    {
        $this->loginAs($this->anna);
        $page = $this->client->request('GET', '/s/mautomic/assistant');
        $this->assertStringNotContainsString('Admin', $page->filter('#assistant-keys')->text(), 'Only own keys.');

        $form = $page->filter('#assistant-new')->form();
        $form['name']->setValue('Laptop <b>');
        $form['days']->setValue('365');
        $page = $this->client->submit($form);
        $key  = $page->filter('#new-key input')->first()->attr('value');
        $this->assertStringStartsWith('mautomic_crm_', $key);
        $this->assertStringContainsString('Laptop <b>', $page->filter('#assistant-keys')->text());

        $saved = $this->em->getRepository(AccessKey::class)->findOneBy(['name' => 'Laptop <b>']);
        $this->assertNotSame($key, $saved->getHash());
        $this->assertCount(0, $this->client->request('GET', '/s/mautomic/assistant')->filter('#new-key'), 'Shown once.');
        $this->assertSame(2, $this->tool('list_deals', [], $key)['total']);

        $page = $this->client->request('GET', '/s/mautomic/assistant');
        $this->client->submit($page->filter("form[action$='/assistant/{$saved->getId()}/delete']")->form());
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $key);
        $this->assertResponseStatusCodeSame(401);

        $others = $this->em->getRepository(AccessKey::class)->findOneBy(['name' => 'Admin']);
        $this->client->request('POST', "/s/mautomic/assistant/{$others->getId()}/delete");
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAdministratorSeesAllKeysAndTheSwitch(): void
    {
        $this->loginAs($this->em->getRepository(User::class)->findOneBy(['username' => 'admin']));
        $keys = $this->client->request('GET', '/s/mautomic/assistant')->filter('#assistant-keys')->text();
        $this->assertStringContainsString('Anna', $keys);

        $this->assertSame('MCP server', trim($this->client->request('GET', '/s/mautomic/dashboard')->filter('#mcp-server')->text()));
        $form = $this->client->request('GET', '/s/mautomic-crm/settings')->filter('form[name=crm_settings]')->form();
        $this->assertSame('1', $form['crm_settings[assistant]']->getValue());
        $form['crm_settings[assistant]']->setValue('0');
        $this->client->submit($form);
        $this->assertCount(0, $this->client->request('GET', '/s/mautomic/dashboard')->filter('#mcp-server'));
        $this->assertCount(1, $this->client->request('GET', '/s/mautomic/assistant')->filter('#assistant-off'));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments = [], ?string $key = null): array
    {
        $result = $this->modern('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $key)['result'];
        $this->assertFalse($result['isError'], $result['content'][0]['text']);
        $this->assertEquals($result['structuredContent'], json_decode($result['content'][0]['text'], true));

        return $result['structuredContent'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function toolError(string $name, array $arguments, ?string $key = null): string
    {
        $result = $this->modern('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $key)['result'];
        $this->assertTrue($result['isError']);

        return $result['content'][0]['text'];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function modern(string $method, array $params = [], ?string $key = null): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
            'io.modelcontextprotocol/clientInfo'         => ['name' => 'test', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ];
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 'a1', 'method' => $method, 'params' => $params], $key ?? $this->adminKey, array_filter([
            'HTTP_MCP-Protocol-Version' => '2026-07-28',
            'HTTP_Mcp-Method'           => $method,
            'HTTP_Mcp-Name'             => $params['name'] ?? null,
        ]));
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame('a1', $answer['id']);

        return $answer;
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function legacy(string $method, array $params = [], array $headers = []): array
    {
        $answer = $this->send(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], $this->adminKey, $headers);
        $this->assertResponseIsSuccessful();

        return $answer;
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>|null
     */
    private function send(array $message, ?string $key, array $headers = []): ?array
    {
        $this->client->request('POST', self::URL, [], [], $headers + ['CONTENT_TYPE' => 'application/json'] + (null === $key ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$key]), json_encode($message, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
