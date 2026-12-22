<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\EventListener\ContactTabSubscriber;
use MauticPlugin\MautomicCrmBundle\Form\ContactChoices;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ContactTabSubscriberTest extends MauticMysqlTestCase
{
    private const CONTACT_VIEW = ['lead:leads' => ['viewown', 'viewother']];

    public function testTabShowsDealsTasksAndNotesOfTheContact(): void
    {
        $contact  = $this->createContact('Marta');
        $other    = $this->createContact('Tom');
        $pipeline = $this->createPipeline();
        $deal     = $this->createDeal('Website rebuild', $pipeline, 'Proposal', $contact);
        $this->createDeal('Support plan', $pipeline, 'Closed Won', $contact);
        $this->createDeal('Unpublished deal', $pipeline, 'Proposal', $contact)->setIsPublished(false);
        $this->createDeal('Deal of Tom', $pipeline, 'Proposal', $other);

        $this->createTask('Direct task', $contact);
        $this->createTask('Task through the deal', null, $deal)->setDueDate(new \DateTime('-1 day'));
        $this->createTask('Finished task', $contact)->setStatus('completed');
        $this->createTask('Task of Tom', $other);

        $this->createNote('Waiting for the board', $contact);
        $this->createNote('Note on the deal', null, $deal);
        $this->createNote('Note about Tom', $other);
        $this->em->flush();

        $crawler = $this->openContact($contact);

        $this->assertSame('1', trim($crawler->filter('#MautomicCrmDealCount')->text()), 'The tab counts open, published deals.');
        $this->assertCount(1, $crawler->filter('a[href="#mautomic-crm-container"][data-toggle="tab"][data-bs-toggle="tab"]'));

        $this->assertSame(['Website rebuild', 'Support plan'], $crawler->filter('#mautomic-crm-deals tbody a')->each(static fn (Crawler $link): string => $link->text()), 'Open deals come first.');
        $this->assertStringContainsString('18,000.00 EUR', $crawler->filter('#mautomic-crm-deals')->text());

        $this->assertSame(['Task through the deal', 'Direct task'], $crawler->filter('#mautomic-crm-tasks tbody a')->each(static fn (Crawler $link): string => $link->text()), 'Tasks without a due date come last.');
        $this->assertCount(1, $crawler->filter('#mautomic-crm-tasks .label-danger'), 'Only the late task is marked as overdue.');

        $notes = $crawler->filter('#mautomic-crm-notes')->text();
        $this->assertStringContainsString('Waiting for the board', $notes);
        $this->assertStringContainsString('Note on the deal', $notes);
        $this->assertStringNotContainsString('Note about Tom', $notes);
    }

    public function testEmptyTabOffersTheButtons(): void
    {
        $contact = $this->createContact('Marta');
        $this->em->flush();

        $tab = $this->openContact($contact)->filter('#mautomic-crm-container');

        $this->assertStringContainsString('No deals with this contact yet.', $tab->text());
        $this->assertStringContainsString('No open tasks for this contact.', $tab->text());
        $this->assertStringContainsString('No CRM notes about this contact yet.', $tab->text());
        foreach (['deals', 'tasks', 'notes'] as $path) {
            $this->assertCount(1, $tab->filter('a[href$="/s/mautomic/'.$path.'/new?contactId='.$contact->getId().'"]'), $path);
        }
    }

    public function testOnlyTheLatestNotesAreShown(): void
    {
        $contact = $this->createContact('Marta');
        for ($i = 1; $i <= ContactTabSubscriber::LATEST_NOTES + 1; ++$i) {
            $this->createNote("Note number {$i}", $contact)->setDateAdded(new \DateTime("2026-01-0{$i} 10:00:00"));
        }
        $this->em->flush();

        $notes = $this->openContact($contact)->filter('#mautomic-crm-notes');

        $this->assertCount(ContactTabSubscriber::LATEST_NOTES, $notes->filter('.panel'));
        $this->assertStringNotContainsString('Note number 1', $notes->text());
    }

    public function testUserWithoutDealAccessSeesNoTab(): void
    {
        $contact = $this->createContact('Marta');
        $this->createDeal('Secret deal', $this->createPipeline(), 'Proposal', $contact);
        $this->em->flush();

        $this->switchUser($this->createUserWithPermissions(self::CONTACT_VIEW + ['mautomic_crm:tasks' => ['viewown', 'viewother']]));
        $crawler = $this->openContact($contact);

        $this->assertCount(0, $crawler->filter('a[href="#mautomic-crm-container"]'));
        $this->assertCount(0, $crawler->filter('#mautomic-crm-container'));
    }

    public function testUserWhoMayViewOwnDealsSeesOnlyThose(): void
    {
        $contact  = $this->createContact('Marta');
        $pipeline = $this->createPipeline();
        $foreign  = $this->createDeal('Deal of a colleague', $pipeline, 'Proposal', $contact);
        $own      = $this->createDeal('My deal', $pipeline, 'Proposal', $contact);
        $this->createTask('Task on a hidden deal', $contact, $foreign);
        $this->createNote('Secret note', $contact);
        $user = $this->createUserWithPermissions(self::CONTACT_VIEW + [
            'mautomic_crm:deals' => ['viewown'],
            'mautomic_crm:tasks' => ['viewown', 'viewother'],
        ]);
        $own->setCreatedBy($user);
        $foreign->setCreatedBy(1);
        $this->em->persist($own);
        $this->em->persist($foreign);
        $this->em->flush();
        $this->switchUser($user);

        $crawler = $this->openContact($contact);
        $tab     = $crawler->filter('#mautomic-crm-container');

        $this->assertSame('1', trim($crawler->filter('#MautomicCrmDealCount')->text()));
        $this->assertStringContainsString('My deal', $tab->text());
        $this->assertStringContainsString('Task on a hidden deal', $tab->text());
        $this->assertStringNotContainsString('Deal of a colleague', $tab->text());
        $this->assertStringNotContainsString('Secret note', $tab->text());
        $this->assertCount(0, $tab->filter('a[href*="/new?contactId="]'), 'No buttons without the permission to create.');
    }

    public function testNewDealStartedFromContactIsSavedForThatContact(): void
    {
        $contact = $this->createContact('Marta');
        $this->createPipeline();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new?contactId='.$contact->getId());
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name=deal]')->form();
        $this->assertSame((string) $contact->getId(), $form['deal[contact]']->getValue());

        $form['deal[name]']->setValue('Deal from the contact page');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $deal = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'Deal from the contact page']);
        $this->assertInstanceOf(Deal::class, $deal);
        $this->assertSame($contact->getId(), $deal->getContact()?->getId());
    }

    public function testSavedTaskLeadsBackToTheContact(): void
    {
        $contact = $this->createContact('Marta');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/tasks/new?contactId='.$contact->getId());
        $form    = $crawler->filter('form[name=task]')->form();
        $this->assertSame((string) $contact->getId(), $form['task[contact]']->getValue());
        $form['task[title]']->setValue('Send the quote');
        $this->client->submit($form);

        $this->assertOnContactPage($contact);
        $task = $this->em->getRepository(Task::class)->findOneBy(['title' => 'Send the quote']);
        $this->assertSame($contact->getId(), $task?->getContact()?->getId());
    }

    public function testSavedNoteLeadsBackToTheContact(): void
    {
        $contact = $this->createContact('Marta');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/notes/new?contactId='.$contact->getId());
        $form    = $crawler->filter('form[name=note]')->form();
        $this->assertSame((string) $contact->getId(), $form['note[contact]']->getValue());
        $form['note[text]']->setValue('Prefers phone calls');
        $this->client->submit($form);

        $this->assertOnContactPage($contact);
        $note = $this->em->getRepository(Note::class)->findOneBy(['text' => 'Prefers phone calls']);
        $this->assertSame($contact->getId(), $note?->getContact()?->getId());
    }

    public function testFormsOpenedInThePageKeepTheContactInTheAddress(): void
    {
        $contact = $this->createContact('Marta');
        $this->em->flush();

        foreach (['deals', 'tasks', 'notes'] as $path) {
            $url = '/s/mautomic/'.$path.'/new?contactId='.$contact->getId();
            $this->client->xmlHttpRequest(Request::METHOD_GET, $url);
            $this->assertResponseIsSuccessful();
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringEndsWith($url, $response['route']);
        }
    }

    public function testCancelledDealLeadsBackToTheContact(): void
    {
        $contact = $this->createContact('Marta');
        $this->createPipeline();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/deals/new?contactId='.$contact->getId());
        $form    = $crawler->filter('form[name=deal]')->form();
        $values  = $form->getPhpValues();
        unset($values['deal']['buttons']);
        $values['deal']['buttons']['cancel'] = '';
        $this->client->request(Request::METHOD_POST, $form->getUri(), $values);

        $this->assertOnContactPage($contact);
        $this->assertSame(0, $this->em->getRepository(Deal::class)->count([]));
    }

    public function testContactBeyondTheListLimitIsSelectedAndKept(): void
    {
        for ($i = 1; $i <= ContactChoices::LIMIT; ++$i) {
            $this->createContact('Contact', sprintf('A%03d', $i));
        }
        $contact = $this->createContact('Marta', 'Zzz');
        $deal    = $this->createDeal('Existing deal', $this->createPipeline(), 'Proposal', $contact);
        $this->em->flush();
        $dealId    = $deal->getId();
        $contactId = $contact->getId();

        foreach (['tasks/new?contactId='.$contactId => 'task', 'notes/new?contactId='.$contactId => 'note', 'deals/edit/'.$dealId => 'deal'] as $path => $name) {
            $crawler = $this->client->request(Request::METHOD_GET, '/s/mautomic/'.$path);
            $form    = $crawler->filter("form[name={$name}]")->form();
            $this->assertSame((string) $contactId, $form["{$name}[contact]"]->getValue(), $path);
        }

        $form['deal[name]']->setValue('Renamed deal');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $deal = $this->em->find(Deal::class, $dealId);
        $this->assertSame('Renamed deal', $deal?->getName());
        $this->assertSame($contactId, $deal->getContact()?->getId(), 'Editing a deal must not clear its contact.');
    }

    public function testUserWithoutPermissionCannotStartNotesOrTasks(): void
    {
        $contact = $this->createContact('Marta');
        $this->em->flush();
        $this->switchUser($this->createUserWithPermissions(self::CONTACT_VIEW + ['mautomic_crm:deals' => ['viewown', 'viewother']]));

        foreach (['deals', 'tasks', 'notes'] as $path) {
            $this->client->request(Request::METHOD_GET, '/s/mautomic/'.$path.'/new?contactId='.$contact->getId());
            $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    private function openContact(Lead $contact): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/view/'.$contact->getId());
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    private function assertOnContactPage(Lead $contact): void
    {
        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('/s/contacts/view/'.$contact->getId(), $this->client->getRequest()->getUri());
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
        $this->assertGreaterThan(0, $this->em->getRepository(Permission::class)->count(['role' => $role]));

        return $user;
    }

    private function switchUser(User $user): void
    {
        $this->logoutUser();
        $this->loginUser($user);
    }

    private function createContact(string $firstName, string $lastName = 'Keller'): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstName);
        $contact->setLastname($lastName);
        $contact->setEmail(strtolower($firstName.'.'.$lastName).'@example.com');
        $this->em->persist($contact);

        return $contact;
    }

    private function createPipeline(): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName('New business');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        foreach (['Proposal' => 'open', 'Closed Won' => 'won'] as $name => $type) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setPipeline($pipeline);
            $stage->setOrder($pipeline->getStages()->count() + 1);
            $stage->setProbability(50);
            $stage->setType($type);
            $this->em->persist($stage);
            $pipeline->addStage($stage);
        }

        return $pipeline;
    }

    private function createDeal(string $name, Pipeline $pipeline, string $stageName, Lead $contact): Deal
    {
        $stage = $pipeline->getStages()->filter(static fn (Stage $stage): bool => $stage->getName() === $stageName)->first();
        \assert($stage instanceof Stage);

        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($pipeline);
        $deal->setStage($stage);
        $deal->setContact($contact);
        $deal->setAmount('18000');
        $deal->setCurrency('EUR');
        $deal->setIsPublished(true);
        $this->em->persist($deal);

        return $deal;
    }

    private function createTask(string $title, ?Lead $contact, ?Deal $deal = null): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setContact($contact);
        $task->setDeal($deal);
        $task->setStatus('open');
        $task->setPriority('normal');
        $this->em->persist($task);

        return $task;
    }

    private function createNote(string $text, ?Lead $contact, ?Deal $deal = null): Note
    {
        $note = new Note();
        $note->setText($text);
        $note->setType('call');
        $note->setContact($contact);
        $note->setDeal($deal);
        $this->em->persist($note);

        return $note;
    }
}
