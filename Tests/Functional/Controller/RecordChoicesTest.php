<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Form\RecordChoices;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;

/**
 * Contacts, companies, deals, pipelines and stages that can be chosen in forms, and what is found by typing.
 */
class RecordChoicesTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    public function testAContactThatIsNotOnTheFirstPageCanBeChosen(): void
    {
        for ($i = 1; $i <= RecordChoices::LIMIT; ++$i) {
            $this->createContact(sprintf('A%03d', $i));
        }
        $contact  = $this->createContact('Zoe', 'zoe@example.com');
        $pipeline = $this->createPipeline();
        $this->em->flush();

        $page   = $this->client->request('GET', '/s/mautomic/deals/new');
        $select = $page->filter('#deal_contact');
        $this->assertSame('plugin:mautomicCrm:findContacts', $select->attr('data-chosen-lookup'));
        $this->assertCount(0, $select->filter('option[value="'.$contact->getId().'"]'));
        $this->assertSame([['value' => $contact->getId(), 'text' => 'Zoe (zoe@example.com)']], $this->find('findContacts', 'zoe'));

        $form   = $page->filter('form[name=deal]')->form();
        $values = $form->getPhpValues();
        $values['deal']['contact']  = (string) $contact->getId();
        $values['deal']['pipeline'] = (string) $pipeline->getId();
        $values['deal']['stage']    = (string) $this->stage($pipeline, 'Lead')->getId();
        // With an error the contact is still there
        $again = $this->client->request('POST', $form->getUri(), $values);
        $this->assertSame((string) $contact->getId(), $again->filter('#deal_contact option[selected]')->attr('value'));

        $values['deal']['name'] = 'For Zoe';
        $this->client->request('POST', $form->getUri(), $values);
        $this->assertSame($contact->getId(), $this->em->getRepository(Deal::class)->findOneBy(['name' => 'For Zoe'])?->getContact()?->getId());
    }

    public function testOnlyOwnRecordsAreOffered(): void
    {
        $pipeline = $this->createPipeline();
        $julia    = $this->createUser('julia', self::OWN);
        $admin    = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->createDeal('Website of Julia', $pipeline, 'Lead', $julia);
        $secret = $this->createDeal('Website of the admin', $pipeline, 'Lead', $admin);
        $this->createContact('Marta');
        $this->createCompany('Acme');
        $task = $this->createTask('Call', $julia, $secret);
        $this->em->flush();

        $this->loginAs($julia);
        $this->assertSame(['Website of Julia'], array_column($this->find('findDeals', 'website'), 'text'));
        $this->assertSame([], $this->find('findContacts', 'marta'));
        $this->assertSame([], $this->find('findCompanies', 'acme'));

        $page = $this->client->request('GET', '/s/mautomic/tasks/new');
        $this->assertStringNotContainsString('Website of the admin', $page->filter('#task_deal')->text());
        $form = $page->filter('form[name=task]')->form();
        $this->client->request('POST', $form->getUri(), array_replace_recursive($form->getPhpValues(), ['task' => ['title' => 'Sneaky', 'deal' => (string) $secret->getId()]]));
        $this->assertNull($this->em->getRepository(Task::class)->findOneBy(['title' => 'Sneaky']));

        // Somebody else linked the deal, and a change of the task keeps it
        $form = $this->client->request('GET', '/s/mautomic/tasks/edit/'.$task->getId())->filter('form[name=task]')->form();
        $this->client->submit($form, ['task[title]' => 'Call again']);
        $this->em->clear();
        $task = $this->em->find(Task::class, $task->getId());
        $this->assertSame(['Call again', $secret->getId()], [$task?->getTitle(), $task?->getDeal()?->getId()]);
    }

    public function testADealStaysInAnUnpublishedPipeline(): void
    {
        $old = $this->createPipeline('Old');
        $old->setIsPublished(false);
        $this->createPipeline('Another');
        $deal = $this->createDeal('Won long ago', $old, 'Won');
        $this->em->flush();

        $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$deal->getId())->filter('form[name=deal]')->form();
        $this->client->submit($form, ['deal[name]' => 'Renamed']);
        $this->em->clear();
        $deal = $this->em->find(Deal::class, $deal->getId());
        $this->assertSame(['Renamed', 'Old', 'Won'], [$deal?->getName(), $deal?->getPipeline()?->getName(), $deal?->getStage()?->getName()]);
    }

    public function testThePipelineFollowsTheStage(): void
    {
        $sales    = $this->createPipeline();
        $partners = $this->createPipeline('Partners');
        $deal     = $this->createDeal('Deal', $sales);
        $this->em->flush();
        $this->em->clear();

        $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$deal->getId())->filter('form[name=deal]')->form();
        $this->client->submit($form, ['deal[stage]' => (string) $this->stage($partners, 'Proposal')->getId()]);
        $this->em->clear();
        $deal = $this->em->find(Deal::class, $deal->getId());
        $this->assertSame(['Partners', 'Proposal'], [$deal?->getPipeline()?->getName(), $deal?->getStage()?->getName()]);
    }

    public function testDealsAndTasksAreFoundAtTheTopOfMautic(): void
    {
        $pipeline = $this->createPipeline();
        $julia    = $this->createUser('julia', self::OWN);
        $deal     = $this->createDeal('Website', $pipeline, 'Lead', $julia);
        $deal->setCompany($this->createCompany('Acme'));
        $this->createDeal('Shop for Acme', $pipeline);
        $this->createTask('Call Acme', $julia);
        $this->em->flush();

        $search = function (): string {
            $this->setCsrfHeader();
            $this->client->request('GET', '/s/ajax?action=globalSearch&global_search=acme&tmp=list', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            $this->assertResponseIsSuccessful();

            return (string) json_decode((string) $this->client->getResponse()->getContent(), true)['newContent'];
        };

        foreach (['Website', 'Shop for Acme', 'Call Acme'] as $name) {
            $this->assertStringContainsString($name, $search());
        }

        $this->loginAs($julia);
        $this->assertStringContainsString('Website', $search());
        $this->assertStringNotContainsString('Shop for Acme', $search());
    }

    /**
     * @return array<array{value: int, text: string}>
     */
    private function find(string $action, string $text): array
    {
        $this->setCsrfHeader();
        $this->client->request('GET', '/s/ajax?action=plugin:mautomicCrm:'.$action.'&text='.$text, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
