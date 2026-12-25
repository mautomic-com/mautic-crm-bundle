<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\CompanyModel;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;

class MergeSubscriberTest extends MauticMysqlTestCase
{
    use RecordsTrait;

    public function testRecordsMoveToTheContactThatStays(): void
    {
        $winner   = $this->createContact('Marta');
        $loser    = $this->createContact('Martha');
        $pipeline = $this->createPipeline();

        $onlyLoser = $this->createDeal('Only the loser', $pipeline);
        $onlyLoser->setContact($loser);
        $onlyLoser->getPeople()[0]->setRole(DealContact::ROLE_CHAMPION);
        $both = $this->createDeal('Both', $pipeline);
        $both->setContact($loser);
        $both->getPeople()[0]->setRole(DealContact::ROLE_FINANCE);
        $this->em->persist(new DealContact($both, $winner));
        $task = $this->createTask('Call', null, null, $loser);
        $note = $this->createNote('Prefers email', null, null, $loser);
        $mailbox = (new Mailbox())->setName('Sales')->setEmail('sales@example.com')->setPassword('x')->setImapHost('localhost')->setSmtpHost('localhost');
        $thread  = (new MailThread($mailbox, 'Hello', 'martha@example.com'))->setContact($loser);
        $this->em->persist($mailbox);
        $this->em->persist($thread);
        $this->em->flush();
        [$winnerId, $loserId] = [$winner->getId(), $loser->getId()];

        static::getContainer()->get(ContactMerger::class)->merge($winner, $loser);
        $this->em->clear();

        $this->assertNull($this->em->find(Lead::class, $loserId));
        foreach ([$onlyLoser->getId() => DealContact::ROLE_CHAMPION, $both->getId() => DealContact::ROLE_FINANCE] as $id => $role) {
            $deal = $this->em->find(Deal::class, $id);
            $this->assertEquals($winnerId, $deal->getContact()?->getId());
            $this->assertCount(1, $deal->getPeople());
            $this->assertSame($role, $deal->getPeople()[0]->getRole());
            $this->assertTrue($deal->getPeople()[0]->isPrimary());
        }
        $this->assertEquals($winnerId, $this->em->find(Task::class, $task->getId())->getContact()?->getId());
        $this->assertEquals($winnerId, $this->em->find(Note::class, $note->getId())->getContact()?->getId());
        $this->assertEquals($winnerId, $this->em->find(MailThread::class, $thread->getId())->getContact()?->getId());
    }

    public function testDealsMoveToTheCompanyThatStays(): void
    {
        $winner = $this->createCompany('Acme');
        $loser  = $this->createCompany('Acme Ltd');
        $deal   = $this->createDeal('Website', $this->createPipeline());
        $deal->setCompany($loser);
        $this->em->flush();
        $winnerId = $winner->getId();

        static::getContainer()->get(CompanyModel::class)->companyMerge($winner, $loser);
        $this->em->clear();

        $this->assertEquals($winnerId, $this->em->find(Deal::class, $deal->getId())->getCompany()?->getId());
    }
}
