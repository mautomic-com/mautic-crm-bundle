<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class DealNewPersonTest extends MauticMysqlTestCase
{
    private Lead $marta;

    private Lead $tom;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();

        $pipeline = new Pipeline();
        $pipeline->setName('Sales');
        $pipeline->setIsPublished(true);
        $stage = new Stage();
        $stage->setName('Proposal');
        $stage->setOrder(1);
        $stage->setProbability(50);
        $stage->setType('open');
        $stage->setPipeline($pipeline);
        $pipeline->addStage($stage);
        $this->em->persist($pipeline);
        $this->em->persist($stage);

        $this->marta = $this->createContact('Marta', 'Keller');
        $this->tom   = $this->createContact('Tom', 'Reed');

        $this->deal = $this->createDeal('Website rebuild', $pipeline, $stage);
        $this->deal->setContact($this->marta);
        $this->em->flush();
    }

    public function testNewAddressCreatesContactOnTheDeal(): void
    {
        $this->assertCount(1, $this->openDeal($this->deal)->filter('#deal-people [data-person-new]'));
        $this->assertSame('new', $this->lookUp('anna@example.com')['status']);
        $this->assertSame(2, $this->countContacts(), 'Looking up changes nothing');

        $this->assertSame('added', $this->submitNew($this->deal, 'anna@example.com', 'Anna', 'Nowak')['status']);

        $contact = $this->connection->fetchAssociative('SELECT id, firstname, lastname, email, owner_id FROM '.MAUTIC_TABLE_PREFIX."leads WHERE email = 'anna@example.com'");
        $this->assertIsArray($contact);
        $this->assertSame(['Anna', 'Nowak'], [$contact['firstname'], $contact['lastname']]);
        $this->assertNotNull($contact['owner_id'], 'The user who adds the person owns the contact');

        $people = $this->openDeal($this->deal)->filter('#deal-people li')->each(static fn (Crawler $li): array => [$li->filter('a')->text(), $li->filter('.label')->extract(['_text'])]);
        $this->assertSame([['Marta Keller', ['Primary']], ['Anna Nowak', ['Finance']]], $people);
    }

    public function testNameIsOptionalAndTheFirstPersonIsPrimary(): void
    {
        $deal = $this->createDeal('Empty deal', $this->deal->getPipeline(), $this->deal->getStage());
        $this->em->flush();

        $this->assertSame('added', $this->submitNew($deal, 'anna@example.com')['status']);

        $row = $this->openDeal($deal)->filter('#deal-people li');
        $this->assertSame('anna@example.com', $row->filter('a')->text());
        $this->assertSame(['Primary', 'Finance'], $row->filter('.label')->extract(['_text']));
    }

    public function testExistingContactIsReusedAndKeepsTheirName(): void
    {
        $answer = $this->lookUp(' TOM@Example.com ');
        $this->assertSame('existing', $answer['status']);
        $this->assertStringContainsString('Tom Reed', $answer['message']);

        $this->assertSame('added', $this->submitNew($this->deal, ' TOM@Example.com ', 'Someone', 'Else')['status']);

        $this->assertSame(2, $this->countContacts());
        $this->assertSame([(int) $this->marta->getId(), (int) $this->tom->getId()], $this->people());
        $this->assertStringContainsString('Tom Reed', $this->openDeal($this->deal)->filter('#deal-people')->text());
    }

    public function testPersonAlreadyOnTheDealIsNotAddedAgain(): void
    {
        foreach ([$this->lookUp('marta@example.com'), $this->submitNew($this->deal, 'marta@example.com')] as $answer) {
            $this->assertSame(['status' => 'on_deal', 'message' => 'Marta Keller is already on this deal.'], $answer);
        }

        $this->assertSame([(int) $this->marta->getId()], $this->people());
    }

    public function testInvalidInputChangesNothing(): void
    {
        $this->assertSame('invalid', $this->lookUp('not an address')['status']);
        $this->assertSame('invalid', $this->lookUp('')['status']);
        $this->assertSame('This is not a valid email address.', $this->submitNew($this->deal, 'not an address')['message']);
        $this->assertSame(['status' => 'form', 'message' => 'Choose a role.'], $this->submitNew($this->deal, 'anna@example.com', role: ''));

        $this->assertSame(2, $this->countContacts());
        $this->assertSame([(int) $this->marta->getId()], $this->people());
    }

    public function testContactTheUserMayNotSeeIsNotRevealed(): void
    {
        $this->loginWith(['mautomic_crm:deals' => ['viewown', 'viewother', 'editown', 'editother'], 'lead:leads' => ['viewown', 'create']]);

        $answer = $this->lookUp('tom@example.com');

        $this->assertSame(['status' => 'hidden', 'message' => "You can't add this address. Ask your administrator."], $answer);
        $this->assertSame('new', $this->lookUp('anna@example.com')['status']);
    }

    public function testPermissionsToEditTheDealAndToCreateContactsAreNeeded(): void
    {
        foreach ([
            ['mautomic_crm:deals' => ['viewown', 'viewother', 'editown', 'editother'], 'lead:leads' => ['viewown', 'viewother']],
            ['mautomic_crm:deals' => ['viewown', 'viewother'], 'lead:leads' => ['viewown', 'viewother', 'create']],
        ] as $permissions) {
            $this->loginWith($permissions);
            foreach (['lookup', 'new'] as $action) {
                $this->post($this->deal, $action, ['email' => 'anna@example.com']);
                $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $action);
            }
        }

        $this->assertSame(2, $this->countContacts());
    }

    /**
     * @return array{status: string, message?: string}
     */
    private function lookUp(string $email): array
    {
        return $this->post($this->deal, 'lookup', ['email' => $email]);
    }

    /**
     * @return array{status: string, message?: string}
     */
    private function submitNew(Deal $deal, string $email, string $firstname = '', string $lastname = '', string $role = DealContact::ROLE_FINANCE): array
    {
        return $this->post($deal, 'new', ['deal_new_person' => [
            'email'     => $email,
            'firstname' => $firstname,
            'lastname'  => $lastname,
            'role'      => $role,
        ]]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{status: string, message?: string}
     */
    private function post(Deal $deal, string $action, array $data): array
    {
        $this->client->request('POST', "/s/mautomic/deals/{$deal->getId()}/people/{$action}", $data);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? ['status' => ''];
    }

    private function openDeal(Deal $deal): Crawler
    {
        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @param array<string, string[]> $permissions
     */
    private function loginWith(array $permissions): void
    {
        $name = 'user'.random_int(1, 1_000_000);
        $role = new Role();
        $role->setName($name);
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName('Julia');
        $user->setLastName('Brandt');
        $user->setUsername($name);
        $user->setEmail($name.'@example.com');
        $user->setPassword('unused-in-this-test');
        $user->setRole($role);
        $this->em->persist($user);

        static::getContainer()->get(RoleModel::class)->setRolePermissions($role, $permissions);
        $this->em->flush();

        $this->logoutUser();
        $this->loginUser($user);
    }

    private function countContacts(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'leads');
    }

    /**
     * @return int[]
     */
    private function people(): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT contact_id FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deal_contacts WHERE deal_id = ? ORDER BY id',
            [$this->deal->getId()]
        ));
    }

    private function createDeal(string $name, ?Pipeline $pipeline, ?Stage $stage): Deal
    {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($pipeline);
        $deal->setStage($stage);
        $deal->setIsPublished(true);
        $this->em->persist($deal);

        return $deal;
    }

    private function createContact(string $firstname, string $lastname): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstname);
        $contact->setLastname($lastname);
        $contact->setEmail(strtolower($firstname).'@example.com');
        $this->em->persist($contact);

        return $contact;
    }
}
