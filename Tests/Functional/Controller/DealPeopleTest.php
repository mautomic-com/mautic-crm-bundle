<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Entity\AuditLog;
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

class DealPeopleTest extends MauticMysqlTestCase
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

        $this->marta = $this->createContact('Marta', 'Keller', 'COO', 'Halden Foods');
        $this->tom   = $this->createContact('Tom', 'Reed', 'IT Manager', 'Halden Foods');

        $this->deal = new Deal();
        $this->deal->setName('Website rebuild');
        $this->deal->setPipeline($pipeline);
        $this->deal->setStage($stage);
        $this->deal->setContact($this->marta);
        $this->deal->setIsPublished(true);
        $this->em->persist($this->deal);
        $this->em->flush();
        $this->em->clear();
    }

    public function testContactOfDealIsShownAsPrimary(): void
    {
        $row = $this->row($this->openDeal(), 'Marta Keller');

        $this->assertStringContainsString('COO, Halden Foods', $row->text());
        $this->assertSame('Primary', $row->filter('.label')->text());
    }

    public function testAddedPersonIsOnTheDealAndTheDealOnTheirContactPage(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);

        $this->assertResponseIsSuccessful();
        $this->assertSame(['Champion'], $this->row($this->openDeal(), 'Tom Reed')->filter('.label')->extract(['_text']));
        $this->assertPeople([$this->marta, $this->tom], $this->marta);

        $page = $this->client->request('GET', '/s/contacts/view/'.$this->tom->getId());
        $this->assertStringContainsString('Website rebuild', $page->text());
    }

    public function testFormOffersOnlyContactsNotOnTheDeal(): void
    {
        $options = $this->openDeal()->filter('select[name="deal_person[contact]"] option')->extract(['value']);

        $this->assertContains((string) $this->tom->getId(), $options);
        $this->assertNotContains((string) $this->marta->getId(), $options);
    }

    public function testPersonIsNotAddedWithoutRole(): void
    {
        $this->addPerson($this->tom, '');

        $this->assertStringContainsString('Choose a contact who is not on this deal yet, and a role.', (string) $this->client->getResponse()->getContent());
        $this->assertPeople([$this->marta], $this->marta);
    }

    public function testChangingRole(): void
    {
        $this->submitPerson('Marta Keller', 'role', ['role' => DealContact::ROLE_DECISION_MAKER]);

        $this->assertSame(['Primary', 'Decision maker'], $this->row($this->openDeal(), 'Marta Keller')->filter('.label')->extract(['_text']));
    }

    public function testNewPrimaryContactIsOnTheDealList(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);
        $this->submitPerson('Tom Reed', 'primary');

        $this->assertPeople([$this->marta, $this->tom], $this->tom);
        $this->assertSame(['Primary', 'Champion'], $this->row($this->openDeal(), 'Tom Reed')->filter('.label')->extract(['_text']));

        $list = $this->client->request('GET', '/s/mautomic/deals')->filter('#dealTable tbody')->text();
        $this->assertStringContainsString('Tom Reed', $list);
        $this->assertStringNotContainsString('Marta Keller', $list);
    }

    public function testRemovingPrimaryContactNeedsNewOneWhenOthersRemain(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);

        $this->submitPerson('Marta Keller', 'remove');
        $this->assertStringContainsString('Choose a new primary contact first.', (string) $this->client->getResponse()->getContent());
        $this->assertPeople([$this->marta, $this->tom], $this->marta);

        $this->submitPerson('Marta Keller', 'remove', ['newPrimary' => (string) array_search((int) $this->tom->getId(), $this->people(), true)]);
        $this->assertPeople([$this->tom], $this->tom);

        $page = $this->client->request('GET', '/s/contacts/view/'.$this->marta->getId());
        $this->assertStringNotContainsString('Website rebuild', $page->text());
    }

    public function testRemovingTheOnlyPersonLeavesDealWithoutContact(): void
    {
        $this->submitPerson('Marta Keller', 'remove');

        $this->assertPeople([], null);

        // The first person on a deal becomes its primary contact.
        $this->addPerson($this->tom, DealContact::ROLE_USER);
        $this->assertPeople([$this->tom], $this->tom);
    }

    public function testEditFormChangesPrimaryContactAndKeepsThePreviousOne(): void
    {
        $this->saveDealForm(['deal[contact]' => (string) $this->tom->getId()]);

        $this->assertPeople([$this->marta, $this->tom], $this->tom);
    }

    public function testEditFormCannotClearPrimaryContactWhenOthersRemain(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);
        $this->saveDealForm(['deal[contact]' => '']);

        $this->assertStringContainsString('Other people are still on this deal.', (string) $this->client->getResponse()->getContent());
        $this->assertPeople([$this->marta, $this->tom], $this->marta);
    }

    public function testEditFormClearsTheOnlyContact(): void
    {
        $this->saveDealForm(['deal[contact]' => '']);

        $this->assertPeople([], null);
    }

    public function testDeletingPrimaryContactKeepsTheOthers(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);
        $this->em->remove($this->em->getReference(Lead::class, $this->marta->getId()));
        $this->em->flush();
        $this->em->clear();

        $this->assertPeople([$this->tom], null);
        $this->assertStringContainsString('This deal has no primary contact.', $this->openDeal()->filter('#deal-people')->text());

        $this->submitPerson('Tom Reed', 'primary');
        $this->assertPeople([$this->tom], $this->tom);
    }

    public function testChangesOfPeopleAreInTheAuditLog(): void
    {
        $this->addPerson($this->tom, DealContact::ROLE_CHAMPION);

        $log = $this->em->getRepository(AuditLog::class)->findOneBy(['object' => 'mautomic_crm.deal', 'objectId' => $this->deal->getId()], ['id' => 'DESC']);
        $this->assertInstanceOf(AuditLog::class, $log);
        $this->assertSame([null, 'champion'], $log->getDetails()['people'][$this->tom->getId()] ?? null);
    }

    public function testRequestWithoutTokenChangesNothing(): void
    {
        $personId = array_key_first($this->people());
        $this->client->request('POST', "/s/mautomic/deals/{$this->deal->getId()}/people/{$personId}", ['task' => 'remove']);

        $this->assertPeople([$this->marta], $this->marta);
    }

    public function testUserWithoutEditPermissionCannotChangePeople(): void
    {
        $personId = array_key_first($this->people());
        $user     = $this->createUserWhoOnlyViewsDeals();
        $this->logoutUser();
        $this->loginUser($user);

        foreach (['people', 'people/'.$personId] as $path) {
            $this->client->request('POST', "/s/mautomic/deals/{$this->deal->getId()}/{$path}", ['task' => 'remove']);
            $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $path);
        }
        $this->assertPeople([$this->marta], $this->marta);
    }

    private function createUserWhoOnlyViewsDeals(): User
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

        static::getContainer()->get(RoleModel::class)->setRolePermissions($role, ['mautomic_crm:deals' => ['viewown', 'viewother']]);
        $this->em->flush();

        return $user;
    }

    private function openDeal(): Crawler
    {
        $crawler = $this->client->request('GET', '/s/mautomic/deals/view/'.$this->deal->getId());
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    private function row(Crawler $page, string $name): Crawler
    {
        $row = $page->filter('#deal-people li')->reduce(static fn (Crawler $li): bool => $name === $li->filter('a')->text());
        $this->assertCount(1, $row, $name.' is not on the deal.');

        return $row;
    }

    private function addPerson(Lead $contact, string $role): void
    {
        $form = $this->openDeal()->filter('form[name="deal_person"]')->form();
        $form->setValues(['deal_person[contact]' => (string) $contact->getId(), 'deal_person[role]' => $role]);
        $this->client->submit($form);
    }

    /**
     * @param array<string, string> $values
     */
    private function submitPerson(string $name, string $task, array $values = []): void
    {
        $this->client->submit($this->row($this->openDeal(), $name)->filter("button[value={$task}]")->form($values));
        $this->assertResponseIsSuccessful();
    }

    /**
     * @param array<string, string> $values
     */
    private function saveDealForm(array $values): void
    {
        $crawler = $this->client->request('GET', "/s/mautomic/deals/edit/{$this->deal->getId()}");
        $this->client->submit($crawler->filter('form[name=deal]')->form($values));
        $this->assertResponseIsSuccessful();
    }

    private function primaryContactId(): ?int
    {
        $id = $this->connection->fetchOne('SELECT contact_id FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deals WHERE id = ?', [$this->deal->getId()]);

        return null === $id ? null : (int) $id;
    }

    /**
     * Read with SQL: clearing the entity manager between requests would detach the contacts cached for the form.
     *
     * @return array<int, int> ID of the person on the deal => contact ID, in the order they were added
     */
    private function people(): array
    {
        return array_map('intval', $this->connection->fetchAllKeyValue(
            'SELECT id, contact_id FROM '.MAUTIC_TABLE_PREFIX.'mautomic_deal_contacts WHERE deal_id = ? ORDER BY id',
            [$this->deal->getId()]
        ));
    }

    /**
     * @param Lead[] $contacts
     */
    private function assertPeople(array $contacts, ?Lead $primary): void
    {
        $this->assertSame(array_map(static fn (Lead $contact): int => (int) $contact->getId(), $contacts), array_values($this->people()));
        $this->assertSame(null === $primary ? null : (int) $primary->getId(), $this->primaryContactId());
    }

    private function createContact(string $firstname, string $lastname, string $position, string $company): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstname);
        $contact->setLastname($lastname);
        $contact->setPosition($position);
        $contact->setCompany($company);
        $contact->setEmail(strtolower($firstname).'@example.com');
        $this->em->persist($contact);

        return $contact;
    }
}
