<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\MautomicCrmBundle\Controller\DealController;
use MauticPlugin\MautomicCrmBundle\Controller\DealViewController;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\DealView;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Filters and saved views of the deal list.
 */
class DealViewsTest extends MauticMysqlTestCase
{
    private const LIST = '/s/mautomic/deals';

    private User $admin;

    private User $julia;

    private Pipeline $sales;

    private Company $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->julia = $this->createUser('julia', ['viewown', 'viewother']);
        $this->acme  = new Company();
        $this->acme->setName('Acme');
        $this->em->persist($this->acme);

        $this->sales = $this->createPipeline('Sales');
        $renewals    = $this->createPipeline('Renewals');

        $today     = new \DateTime('today');
        $yesterday = new \DateTime('yesterday');
        $now       = $this->createDeal('Now', $this->sales, 0, $this->admin, '1000.00', $today);
        $late      = $this->createDeal('Late', $this->sales, 0, $this->julia, '50.00', $yesterday);
        $won       = $this->createDeal('Won', $this->sales, 1, $this->admin, '700.00', $yesterday);
        $renewal   = $this->createDeal('Renewal', $renewals, 0, $this->admin, '20.00', new \DateTime('+90 days midnight'));
        $renewal->setCompany($this->acme);
        $this->createDeal('Hidden', $this->sales, 2, null, null, null)->setIsPublished(false);

        $this->createField('Contract', 'contract', 'text', [[$now, '100%-A'], [$late, '100 B'], [$won, '']]);
        $this->createField('Source', 'source', 'select', [[$now, 'Fair'], [$late, 'Trade fair']], 'Fair|Trade fair');
        $this->createField('Seats', 'seats', 'number', [[$now, '9'], [$late, '10'], [$won, '']]);
        $this->createField('Kick-off', 'kickoff', 'date', [[$now, '2026-02-01'], [$late, '2026-03-01'], [$won, '']]);
        $this->createField('VIP', 'vip', 'boolean', [[$now, '1'], [$late, '0']]);
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $query
     * @param string[]             $expected
     */
    #[DataProvider('filters')]
    public function testFilters(array $query, array $expected): void
    {
        array_walk_recursive($query, function (mixed &$value): void {
            $value = match ($value) {
                'sales pipeline' => $this->sales->getId(),
                'won stage'      => $this->stages($this->sales)[1]->getId(),
                'julia'          => $this->julia->getId(),
                'acme'           => $this->acme->getId(),
                default          => $value,
            };
        });

        $this->assertDeals($expected, $this->list($query));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string[]}>
     */
    public static function filters(): iterable
    {
        yield 'none' => [[], ['Now', 'Late', 'Won', 'Renewal', 'Hidden']];
        yield 'pipeline' => [['pipeline' => 'sales pipeline'], ['Now', 'Late', 'Won', 'Hidden']];
        yield 'stage' => [['stage' => 'won stage'], ['Won']];
        yield 'open' => [['status' => 'open'], ['Now', 'Late', 'Renewal']];
        yield 'lost' => [['status' => 'lost'], ['Hidden']];
        yield 'owner' => [['owner' => 'julia'], ['Late']];
        yield 'me' => [['owner' => 'me'], ['Now', 'Won', 'Renewal']];
        yield 'company' => [['company' => 'acme'], ['Renewal']];
        yield 'past' => [['close' => 'past'], ['Late', 'Won']];
        yield 'amount' => [['min' => '50', 'max' => '700'], ['Late', 'Won']];
        yield 'text contains' => [['cf' => ['contract' => '100']], ['Now', 'Late']];
        yield 'text with a wildcard' => [['cf' => ['contract' => '100%']], ['Now']];
        yield 'select is exact' => [['cf' => ['source' => 'Fair']], ['Now']];
        yield 'number from' => [['cf' => ['seats' => ['from' => '10']]], ['Late']];
        yield 'number to' => [['cf' => ['seats' => ['to' => '9.5']]], ['Now']];
        yield 'date' => [['cf' => ['kickoff' => ['from' => '2026-02-01', 'to' => '2026-02-28']]], ['Now']];
        yield 'yes' => [['cf' => ['vip' => '1']], ['Now']];
        yield 'no' => [['cf' => ['vip' => '0']], ['Late']];
        yield 'several' => [['status' => 'open', 'cf' => ['contract' => '100', 'vip' => '0']], ['Late']];
        yield 'nothing fits' => [['min' => '99999'], []];
    }

    public function testChipsShowAndRemoveTheFilters(): void
    {
        $list = $this->list([
            'stage' => $this->stages($this->sales)[0]->getId(),
            'owner' => 'me',
            'cf'    => ['vip' => '1', 'seats' => ['from' => '5']],
        ]);
        $chips = $list->filter('.crm-filters__chip');

        $this->assertSame(
            ['Stage: Open stage', 'Owner: Me', 'Seats: 5 – …', 'VIP: Yes'],
            $chips->each(static fn (Crawler $chip): string => trim($chip->text()))
        );
        $removeSeats = (string) $chips->eq(2)->filter('a')->attr('href');
        $this->assertStringContainsString('owner=me', $removeSeats);
        $this->assertStringContainsString('vip', $removeSeats);
        $this->assertStringNotContainsString('seats', $removeSeats);

        $this->assertSame('me', $list->filter('#deal-filter-owner option[selected]')->attr('value'));
        $this->assertSame('1', $list->filter('#deal-filter-cf-vip option[selected]')->attr('value'));
        $this->assertSame('5', $list->filter('#deal-filter-cf-seats-from')->attr('value'));
    }

    public function testFiltersStayWithSearchSortingAndPages(): void
    {
        $list = $this->list(['status' => 'open', 'cf' => ['vip' => '1']]);
        $this->assertStringContainsString('status=open', (string) $list->filter('#list-search')->attr('data-action'));
        $this->assertStringContainsString('&status=open&cf%5Bvip%5D=1', html_entity_decode($list->filter('.panel-footer')->html()));

        // Mautic writes this address into the browser when only the content was replaced
        $this->client->xmlHttpRequest('GET', self::LIST.'?status=open&view=5&tmpl=list');
        $route = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['route'];
        $this->assertStringContainsString('status=open', $route);
        $this->assertStringContainsString('view=5', $route);

        $this->client->followRedirects(false);
        $this->client->request('GET', self::LIST.'/40?status=open');
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/deals/1?status=open', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testViewsToStartWith(): void
    {
        $list = $this->list();
        $this->assertSame(['All deals', 'My open deals', 'Closing this month', 'Overdue'], $this->tabs($list));
        $this->assertSame('All deals', $this->activeTab($list));
        $this->assertCount(0, $list->filter('#deal-view-toggle'), 'There is nothing to save without filters.');

        foreach ([
            'My open deals'      => ['Now', 'Renewal'],
            'Closing this month' => 1 === (int) date('j') ? ['Now'] : ['Now', 'Late'],
            'Overdue'            => ['Late'],
        ] as $name => $deals) {
            $view = $this->client->click($list->selectLink($name)->link());
            $this->assertSame($name, $this->activeTab($view));
            $this->assertDeals($deals, $view);
            $this->assertCount(0, $view->filter('#deal-view-delete'));
        }
    }

    public function testAViewIsNotNarrowedByAnEarlierSearch(): void
    {
        $this->list(['search' => 'nothing like this']);
        $this->assertDeals([], $this->list());

        $list = $this->client->click($this->list()->filter('#deal-views a:contains("My open deals")')->link());

        $this->assertDeals(['Now', 'Renewal'], $list);
        $this->assertSame('', (string) $list->filter('#list-search')->attr('value'));
        $this->assertSame('My open deals', $this->activeTab($list));

        $this->list(['search' => 'nothing like this']);
        $this->assertDeals(['Now', 'Renewal'], $this->save(['status' => 'open', 'owner' => 'me'], 'Mine'));
    }

    public function testASavedViewIsATabAfterTheNextLogin(): void
    {
        $list = $this->save(['status' => 'open', 'cf' => ['vip' => '1']], 'VIP <b>');
        $this->assertSame('VIP <b>', $this->activeTab($list));
        $this->assertDeals(['Now'], $list);

        $this->switchUser($this->admin);
        $list = $this->client->click($this->list()->selectLink('VIP <b>')->link());
        $this->assertSame('VIP <b>', $this->activeTab($list));
        $this->assertDeals(['Now'], $list);

        $this->switchUser($this->julia);
        $this->assertNotContains('VIP <b>', $this->tabs($this->list()), 'The view is private.');
    }

    public function testTheSameNameReplacesOnlyTheUsersOwnView(): void
    {
        $this->save(['status' => 'open'], 'Mine');
        $this->save(['status' => 'won'], 'Mine', true);
        $view = $this->view('Mine');
        $this->assertSame(['status' => 'won'], $view->getFilters());
        $this->assertTrue($view->getIsShared());

        $this->switchUser($this->julia);
        $this->save(['status' => 'lost'], 'Mine');
        $this->em->clear();
        $this->assertCount(2, $this->em->getRepository(DealView::class)->findBy(['name' => 'Mine']));
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('invalidViews')]
    public function testInvalidViewsAreNotSaved(array $query, string $name): void
    {
        $page = $this->client->request('POST', self::LIST.'/views?'.http_build_query($query), ['deal_view' => ['name' => $name]]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Set at least one filter', $page->text());
        $this->assertSame(0, $this->em->getRepository(DealView::class)->count([]));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidViews(): iterable
    {
        yield 'no name' => [['status' => 'open'], ' '];
        yield 'long name' => [['status' => 'open'], str_repeat('x', 101)];
        yield 'no filters' => [['status' => 'nonsense'], 'Name'];
    }

    public function testASharedViewShowsOnlyTheDealsTheUserMayView(): void
    {
        $this->save(['status' => 'open'], 'Team', true);

        $limited = $this->createUser('adam', ['viewown']);
        $this->createDeal('Adams', $this->sales, 0, $limited, '1.00', null)->setCreatedBy($limited);
        $this->em->flush();

        $this->switchUser($limited);
        $list = $this->client->click($this->list()->filter('#deal-views a:contains("Team")')->link());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Shared by', $list->filter('#deal-views li.active')->text());
        $this->assertDeals(['Adams'], $list);
        $this->assertSame(['', 'me', (string) $limited->getId()], $list->filter('#deal-filter-owner option')->each(
            static fn (Crawler $option): string => (string) $option->attr('value')
        ));
    }

    public function testOnlyTheAuthorOrAnAdminDeletesASharedView(): void
    {
        $this->switchUser($this->julia);
        $list = $this->save(['status' => 'open'], 'Julias', true);
        $this->assertCount(1, $list->filter('#deal-view-delete'));
        $id = (int) $this->view('Julias')->getId();

        $this->switchUser($this->createUser('adam', ['viewown', 'viewother']));
        $list = $this->client->click($this->list()->filter('#deal-views a:contains("Julias")')->link());
        $this->assertCount(0, $list->filter('#deal-view-delete'));
        $this->delete($id);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNotNull($this->view('Julias'));

        $this->switchUser($this->julia);
        $this->client->request('POST', self::LIST."/views/{$id}/delete");
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'Without a CSRF token.');
        $this->delete($id);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->view('Julias'));

        $this->save(['status' => 'open'], 'Julias', true);
        $this->switchUser($this->admin);
        $this->delete((int) $this->view('Julias')->getId());
        $this->assertNull($this->view('Julias'));
    }

    public function testViewsNeedThePermissionToViewDeals(): void
    {
        $this->switchUser($this->createUser('nobody', []));

        $this->client->request('POST', self::LIST.'/views?status=open');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAViewWithADeletedCustomFieldStillOpens(): void
    {
        $this->save(['status' => 'won', 'cf' => ['vip' => '1']], 'Old field');
        $field = $this->em->getRepository(DealField::class)->findOneBy(['alias' => 'vip']);
        $field->setIsPublished(false);
        $this->em->persist($field);
        $this->em->flush();

        $list = $this->client->click($this->list()->selectLink('Old field')->link());
        $this->assertSame('Old field', $this->activeTab($list));
        $this->assertDeals(['Won'], $list);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function list(array $query = []): Crawler
    {
        $list = $this->client->request('GET', self::LIST.'?'.http_build_query($query));
        $this->assertResponseIsSuccessful();

        return $list;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function save(array $query, string $name, bool $isShared = false): Crawler
    {
        $form = $this->list($query)->filter('#deal-view-save form')->form(
            ['deal_view[name]' => $name] + ($isShared ? ['deal_view[shared]' => '1'] : [])
        );
        $list = $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        return $list;
    }

    private function delete(int $viewId): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest('POST', self::LIST."/views/{$viewId}/delete");
        $this->em->clear();
    }

    private function view(string $name): ?DealView
    {
        return $this->em->getRepository(DealView::class)->findOneBy(['name' => $name]);
    }

    /**
     * @param string[] $expected
     */
    private function assertDeals(array $expected, Crawler $list): void
    {
        $this->assertEqualsCanonicalizing(
            $expected,
            $list->filter('#dealTable tbody tr td:nth-child(2) a[href*="/deals/view/"]')->each(static fn (Crawler $link): string => trim($link->text()))
        );
    }

    /**
     * @return string[]
     */
    private function tabs(Crawler $list): array
    {
        return $list->filter('#deal-views a')->each(static fn (Crawler $link): string => trim($link->text()));
    }

    private function activeTab(Crawler $list): string
    {
        return trim($list->filter('#deal-views li.active')->text());
    }

    private function switchUser(User $user): void
    {
        $this->logoutUser();
        $user = $this->em->find(User::class, $user->getId());
        $this->loginUser($user);

        // Unlike in a real request, services live on in the test and would remember the previous user
        $container = static::getContainer();
        (new \ReflectionProperty(CorePermissions::class, 'grantedPermissions'))->setValue($container->get(CorePermissions::class), []);
        foreach ([DealController::class, DealViewController::class] as $controller) {
            (new \ReflectionProperty(CommonController::class, 'user'))->setValue($container->get($controller), $user);
        }
    }

    /**
     * @param string[] $permissions
     */
    private function createUser(string $name, array $permissions): User
    {
        $role = new Role();
        $role->setName($name);
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName(ucfirst($name));
        $user->setLastName('Test');
        $user->setUsername($name);
        $user->setEmail($name.'@example.com');
        $user->setPassword('unused-in-this-test');
        $user->setRole($role);
        $this->em->persist($user);

        if ([] !== $permissions) {
            static::getContainer()->get(RoleModel::class)->setRolePermissions($role, ['mautomic_crm:deals' => $permissions]);
        }
        $this->em->flush();

        return $user;
    }

    private function createPipeline(string $name): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName($name);
        foreach (['open', 'won', 'lost'] as $order => $type) {
            $stage = new Stage();
            $stage->setName(ucfirst($type).' stage');
            $stage->setOrder($order);
            $stage->setType($type);
            $pipeline->addStage($stage);
        }
        $this->em->persist($pipeline);

        return $pipeline;
    }

    /**
     * @return Stage[]
     */
    private function stages(Pipeline $pipeline): array
    {
        return array_values($pipeline->getStages()->toArray());
    }

    private function createDeal(string $name, Pipeline $pipeline, int $stage, ?User $owner, ?string $amount, ?\DateTime $closeDate): Deal
    {
        $pipeline = $this->em->contains($pipeline) ? $pipeline : $this->em->find(Pipeline::class, $pipeline->getId());
        $deal     = new Deal();
        $deal->setName($name);
        $deal->setPipeline($pipeline);
        $deal->setStage($this->stages($pipeline)[$stage]);
        $deal->setOwner($owner);
        $deal->setAmount($amount);
        $deal->setCloseDate($closeDate);
        $this->em->persist($deal);

        return $deal;
    }

    /**
     * @param array<array{Deal, string}> $values
     */
    private function createField(string $label, string $alias, string $type, array $values, ?string $properties = null): void
    {
        $field = new DealField();
        $field->setLabel($label);
        $field->setAlias($alias);
        $field->setType($type);
        $field->setProperties($properties);
        $this->em->persist($field);

        foreach ($values as [$deal, $text]) {
            $value = new DealFieldValue();
            $value->setDeal($deal);
            $value->setField($field);
            $value->setValue($text);
            $this->em->persist($value);
        }
    }
}
