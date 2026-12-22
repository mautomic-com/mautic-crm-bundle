<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Form\RecordChoices;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class CompanyTabSubscriberTest extends MauticMysqlTestCase
{
    private const COMPANY_VIEW = ['lead:leads' => ['viewown', 'viewother']];

    /**
     * @var array<string, Stage>
     */
    private array $stages = [];

    protected function setUp(): void
    {
        parent::setUp();

        $pipeline = new Pipeline();
        $pipeline->setName('New business');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        foreach (['open' => 'Proposal', 'won' => 'Signed', 'lost' => 'Gone'] as $type => $name) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setPipeline($pipeline);
            $stage->setOrder(count($this->stages) + 1);
            $stage->setProbability(50);
            $stage->setType($type);
            $this->em->persist($stage);
            $pipeline->addStage($stage);
            $this->stages[$type] = $stage;
        }
    }

    public function testTabShowsTotalsPerCurrencyAndHidesClosedDeals(): void
    {
        $company = $this->createCompany('Halden Foods');
        $contact = new Lead();
        $contact->setFirstname('Marta');
        $contact->setLastname('Keller');
        $this->em->persist($contact);

        $this->createDeal('Website rebuild', $company, 'open', '18000.50')->setContact($contact);
        $this->createDeal('Training', $company, 'open', '9000');
        $this->createDeal('US rollout', $company, 'open', '700', 'USD');
        $this->createDeal('No amount yet', $company, 'open', null);
        $this->createDeal('Support plan', $company, 'won', '24000');
        $this->createDeal('Old offer', $company, 'lost', '5000');
        $this->createDeal('Unpublished', $company, 'open', '1')->setIsPublished(false);
        $this->createDeal('Deal of another company', $this->createCompany('Other'), 'open', '3');
        $this->em->flush();

        $crawler = $this->openCompany($company);

        $this->assertSame('4', trim($crawler->filter('#MautomicCrmCompanyDealCount')->text()));
        $this->assertCount(1, $crawler->filter('a[href="#mautomic-crm-company-deals"][data-bs-toggle="tab"]'));

        $open = $crawler->filter('#mautomic-crm-company-open');
        $this->assertStringContainsString('Open deals: 4', $open->text());
        $this->assertSame(['27,000.50 EUR', '700.00 USD'], $this->texts($open->filter('h3')), 'Currencies are totalled separately.');

        $won = $crawler->filter('#mautomic-crm-company-won');
        $this->assertStringContainsString('Won deals: 1', $won->text());
        $this->assertSame(['24,000.00 EUR'], $this->texts($won->filter('h3')));

        $openDeals = $this->texts($crawler->filter('#mautomic-crm-company-open-deals tbody td:first-child a'));
        $this->assertEqualsCanonicalizing(['Website rebuild', 'Training', 'US rollout', 'No amount yet'], $openDeals);
        $this->assertStringContainsString('Marta Keller', $crawler->filter('#mautomic-crm-company-open-deals')->text());

        $this->assertCount(1, $crawler->filter('details#mautomic-crm-company-closed:not([open])'), 'Won and lost deals are hidden at first.');
        $this->assertSame(['Support plan', 'Old offer'], $this->texts($crawler->filter('#mautomic-crm-company-closed-deals tbody td:first-child a')));
    }

    public function testWonDealMovesFromOpenToWon(): void
    {
        $company = $this->createCompany('Halden Foods');
        $deal    = $this->createDeal('Website rebuild', $company, 'open', '18000');
        $this->em->flush();

        $deal->setStage($this->stages['won']);
        $this->em->persist($deal);
        $this->em->flush();

        $crawler = $this->openCompany($company);

        $this->assertSame('0', trim($crawler->filter('#MautomicCrmCompanyDealCount')->text()));
        $this->assertSame(['-'], $this->texts($crawler->filter('#mautomic-crm-company-open h3')));
        $this->assertSame(['18,000.00 EUR'], $this->texts($crawler->filter('#mautomic-crm-company-won h3')));
        $this->assertStringContainsString('No open deals with this company.', $crawler->filter('#mautomic-crm-company-deals')->text());
    }

    public function testCompanyWithoutDealsOffersTheButton(): void
    {
        $company = $this->createCompany('Halden Foods');
        $this->em->flush();

        $tab = $this->openCompany($company)->filter('#mautomic-crm-company-deals');

        $this->assertStringContainsString('No deals with this company yet.', $tab->text());
        $this->assertCount(1, $tab->filter('a[href$="/s/mautomic/deals/new?companyId='.$company->getId().'"]'));
    }

    public function testUserWithoutDealAccessSeesNoTab(): void
    {
        $company = $this->createCompany('Halden Foods');
        $this->createDeal('Secret deal', $company, 'open', '100');
        $this->em->flush();
        $this->switchUser($this->createUserWithPermissions(self::COMPANY_VIEW));

        $crawler = $this->openCompany($company);

        $this->assertCount(0, $crawler->filter('a[href="#mautomic-crm-company-deals"]'));
        $this->assertCount(0, $crawler->filter('#mautomic-crm-company-deals'));
    }

    public function testTotalsAndListCountOnlyDealsTheUserMayView(): void
    {
        $company = $this->createCompany('Halden Foods');
        $user    = $this->createUserWithPermissions(self::COMPANY_VIEW + ['mautomic_crm:deals' => ['viewown']]);
        $this->createDeal('My deal', $company, 'open', '100')->setCreatedBy($user);
        $this->createDeal('Deal of a colleague', $company, 'open', '9000')->setCreatedBy(1);
        $this->createDeal('Won by a colleague', $company, 'won', '8000')->setCreatedBy(1);
        $this->em->flush();
        $this->switchUser($user);

        $crawler = $this->openCompany($company);
        $tab     = $crawler->filter('#mautomic-crm-company-deals');

        $this->assertSame('1', trim($crawler->filter('#MautomicCrmCompanyDealCount')->text()));
        $this->assertSame(['100.00 EUR'], $this->texts($tab->filter('#mautomic-crm-company-open h3')));
        $this->assertSame(['-'], $this->texts($tab->filter('#mautomic-crm-company-won h3')));
        $this->assertStringNotContainsString('colleague', $tab->text());
        $this->assertCount(0, $tab->filter('a[href*="/deals/new"]'), 'No button without the permission to create.');
    }

    public function testNewDealStartedFromCompanyIsSavedForThatCompany(): void
    {
        $company = $this->createCompany('Halden Foods');
        $this->em->flush();
        $url = '/s/mautomic/deals/new?companyId='.$company->getId();

        $crawler = $this->client->request(Request::METHOD_GET, $url);
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name=deal]')->form();
        $this->assertSame((string) $company->getId(), $form['deal[company]']->getValue());
        $this->assertStringEndsWith($url, $form->getUri());

        $form['deal[name]']->setValue('Deal from the company page');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $deal = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Deal from the company page']);
        $this->assertSame($company->getId(), $deal?->getCompany()?->getId());
    }

    public function testCancelledDealLeadsBackToTheCompany(): void
    {
        $company = $this->createCompany('Halden Foods');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new?companyId='.$company->getId());
        $form    = $crawler->filter('form[name=deal]')->form();
        $values  = $form->getPhpValues();

        $values['deal']['buttons'] = ['cancel' => ''];
        $this->client->request(Request::METHOD_POST, $form->getUri(), $values);

        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('/s/companies/view/'.$company->getId(), $this->client->getRequest()->getUri());
        $this->assertSame(0, $this->em->getRepository(Deal::class)->count([]));
    }

    public function testCompanyBeyondTheListLimitIsKeptWhenTheDealIsEdited(): void
    {
        for ($i = 1; $i <= RecordChoices::LIMIT; ++$i) {
            $this->createCompany(sprintf('A%03d', $i));
        }
        $company = $this->createCompany('Zzz');
        $deal    = $this->createDeal('Existing deal', $company, 'open', '100');
        $this->em->flush();
        $dealId    = $deal->getId();
        $companyId = $company->getId();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/edit/'.$dealId);
        $form    = $crawler->filter('form[name=deal]')->form();
        $this->assertSame((string) $companyId, $form['deal[company]']->getValue());
        $form['deal[name]']->setValue('Renamed deal');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $deal = $this->em->find(Deal::class, $dealId);
        $this->assertSame('Renamed deal', $deal?->getName());
        $this->assertSame($companyId, $deal->getCompany()?->getId());
    }

    private function openCompany(Company $company): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/companies/view/'.$company->getId());
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return string[]
     */
    private function texts(Crawler $crawler): array
    {
        return $crawler->each(static fn (Crawler $node): string => trim($node->text()));
    }

    private function createCompany(string $name): Company
    {
        $company = new Company();
        $company->setName($name);
        $this->em->persist($company);

        return $company;
    }

    private function createDeal(string $name, Company $company, string $stageType, ?string $amount, string $currency = 'EUR'): Deal
    {
        $stage = $this->stages[$stageType];
        $deal  = new Deal();
        $deal->setName($name);
        $deal->setPipeline($stage->getPipeline());
        $deal->setStage($stage);
        $deal->setCompany($company);
        $deal->setAmount($amount);
        $deal->setCurrency($currency);
        $deal->setIsPublished(true);
        $this->em->persist($deal);

        return $deal;
    }

    /**
     * @param array<string, string[]> $permissions
     */
    private function createUserWithPermissions(array $permissions): User
    {
        $role = new Role();
        $role->setName('Limited');
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName('Julia');
        $user->setLastName('Brandt');
        $user->setUsername('julia');
        $user->setEmail('julia@example.com');
        $user->setPassword('unused-in-this-test');
        $user->setRole($role);
        $this->em->persist($user);

        static::getContainer()->get(RoleModel::class)->setRolePermissions($role, $permissions);
        $this->em->flush();

        return $user;
    }

    private function switchUser(User $user): void
    {
        $this->logoutUser();
        $this->loginUser($user);
    }
}
