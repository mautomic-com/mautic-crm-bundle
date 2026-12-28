<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Entity\Notification;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\MailTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class InboxTest extends MauticMysqlTestCase
{
    use MailTrait;
    use RecordsTrait;
    use UsersTrait;

    private const INBOX = '/s/mautomic/inbox';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startMailServer();
    }

    protected function beforeTearDown(): void
    {
        $this->stopMailServer();
    }

    public function testMailboxIsConnectedOnlyWhenItWorks(): void
    {
        $page   = $this->client->request('GET', '/s/mautomic-crm/settings/mailboxes/new');
        $values = [
            'mailbox[email]'        => 'sales@example.com',
            'mailbox[newPassword]'  => 'wrong',
            'mailbox[name]'         => 'Sales',
            'mailbox[imapHost]'     => '127.0.0.1',
            'mailbox[imapPort]'     => (string) $this->mailPorts['imap'],
            'mailbox[imapSecurity]' => 'none',
            'mailbox[smtpHost]'     => '127.0.0.1',
            'mailbox[smtpPort]'     => (string) $this->mailPorts['smtp'],
            'mailbox[smtpSecurity]' => 'none',
        ];
        $page = $this->client->submit($page->selectButton('Save')->form($values));
        $this->assertStringContainsString('refused the login', $page->html());
        $this->assertSame(0, $this->em->getRepository(Mailbox::class)->count([]));

        $this->client->submit($page->selectButton('Save')->form(['mailbox[newPassword]' => 'secret'] + $values));
        $mailbox = $this->em->getRepository(Mailbox::class)->findOneBy([]);
        $this->assertInstanceOf(Mailbox::class, $mailbox);
        $this->assertStringNotContainsString('secret', (string) $mailbox->getPassword());

        // The saved password goes only to the server it was entered for
        $this->em->clear();
        $page = $this->client->request('GET', '/s/mautomic-crm/settings/mailboxes/edit/'.$mailbox->getId());
        $this->assertStringNotContainsString((string) $mailbox->getPassword(), $page->html());
        $page = $this->client->submit($page->selectButton('Save')->form(['mailbox[imapHost]' => 'localhost']));
        $this->assertStringContainsString('Enter the password.', $page->html());
    }

    public function testMessagesBecomeConversations(): void
    {
        $anna = new Lead();
        $anna->setFirstname('Anna')->setEmail('anna@client.test');
        $this->em->persist($anna);
        $this->em->flush();
        $mailbox = $this->createMailbox();
        // The answer is read before the message it answers, which is in the folder with sent messages
        $this->putMail(1, 'a2@client.test', 'Anna <anna@client.test>', 'Re: Offer', "Yes, please.\n\nOn 2026-12-20, Sales wrote:\n> Do you want it?", ['References' => '<a1@example.com>']);
        $this->putMail(2, 'old@client.test', 'old@client.test', 'Long ago', 'Hello?', date: '-20 days');
        $this->putMail(1, 'a1@example.com', 'sales@example.com', 'Offer', 'Do you want it?', ['To' => 'anna@client.test'], 'Sent', '-1 day');

        $this->assertSame(3, $this->sync($mailbox));
        $threads = $this->threads();
        $this->assertSame(['Offer', 'Long ago'], array_keys($threads));
        $this->assertSame($anna->getId(), $threads['Offer']->getContact()?->getId());
        $this->assertTrue($threads['Offer']->isOpen());
        $this->assertFalse($threads['Offer']->isRead());
        $this->assertFalse($threads['Long ago']->isOpen());

        $this->assertSame(0, $this->sync($mailbox));
        // The server numbers its messages anew: the same ones don't come twice
        file_put_contents($this->mailFolder.'/validity', '2');
        $this->assertSame(0, $this->sync($mailbox));

        $page = $this->client->request('GET', self::INBOX);
        $this->assertSame(['Offer'], $this->subjects($page));
        $page = $this->client->click($page->filter('.crm-inbox__row a')->link());
        $this->assertSame(['Do you want it?', 'Yes, please.'], $page->filter('.crm-message__text')->each(static fn (Crawler $text): string => trim($text->text())));
        $this->assertStringContainsString('> Do you want it?', $page->filter('.crm-message__quote')->text());
        $this->assertTrue($this->threads()['Offer']->isRead());
    }

    public function testMessageInTheMiddleJoinsTheConversation(): void
    {
        $mailbox = $this->createMailbox();
        // Some programs name only the message they answer, and ours is read last
        $this->putMail(1, 'a1@client.test', 'anna@client.test', 'Question', 'How much?', date: '-3 hours');
        $this->putMail(2, 'a3@client.test', 'anna@client.test', 'Re: Question', 'Great!', ['In-Reply-To' => '<a2@example.com>']);
        $this->putMail(1, 'a2@example.com', 'sales@example.com', 'Re: Question', '100', ['To' => 'anna@client.test', 'In-Reply-To' => '<a1@client.test>'], 'Sent', '-2 hours');

        $this->assertSame(3, $this->sync($mailbox));
        $this->assertSame(1, $this->em->getRepository(MailThread::class)->count([]));
        $page = $this->openThread('Question');
        $this->assertSame(['How much?', '100', 'Great!'], $page->filter('.crm-message__text')->each(static fn (Crawler $text): string => trim($text->text())));
        $thread = $this->threads()['Question'];
        $this->assertTrue($thread->isOpen());
        $this->assertFalse($thread->isAnswered());
        $this->assertSame('Great!', $thread->getSnippet());
        $this->assertSame(0, $this->sync($mailbox));
    }

    public function testMessageOfAStrangerCanDoNothing(): void
    {
        $mailbox = $this->createMailbox();
        $this->putMail(1, 'x@evil.test', '"<img src=x onerror=alert(1)>" <x@evil.test>', '<script>alert(1)</script>', "<script>alert(2)</script>\nhttps://evil.test/?a=\"onclick=alert(3)\njavascript:alert(4)");
        $this->sync($mailbox);

        foreach ([self::INBOX, self::INBOX.'/conversation/'.current($this->threads())->getId()] as $url) {
            $page = $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $this->assertStringNotContainsString('<script>alert', (string) $this->client->getResponse()->getContent());
            $this->assertCount(0, $page->filter('img[onerror], [onclick*=alert], a[href^=javascript]:contains("alert")'));
        }
        $this->assertSame('noopener noreferrer nofollow', $page->filter('.crm-message__text a')->attr('rel'));
    }

    public function testAnswerIsSentAndReopenedByTheNextMessage(): void
    {
        $mailbox = $this->createMailbox();
        $this->putMail(1, 'q1@client.test', 'Anna <anna@client.test>', 'Question', 'How much?', ['Cc' => 'Piotr <piotr@client.test>']);
        $this->sync($mailbox);
        $page = $this->openThread('Question');
        $form = $page->filter('#thread-reply')->form();
        $this->assertSame('piotr@client.test', $form['cc']->getValue());

        $path = (string) tempnam(sys_get_temp_dir(), 'crm');
        file_put_contents($path, 'our prices');
        $this->client->followRedirects(false);
        $this->client->request('POST', $form->getUri(), ['text' => "Zażółć,\n.\n100 zł", 'done' => '1'] + $form->getPhpValues(), ['files' => [new UploadedFile($path, 'Cennik ż.txt', 'text/plain', null, true)]]);
        $this->client->followRedirect();
        $this->client->followRedirects(true);
        $this->assertResponseIsSuccessful();

        $sent = $this->sentMail();
        $this->assertSame(['anna@client.test', 'piotr@client.test'], $sent['to'] ?? null);
        $this->assertStringContainsString('In-Reply-To: <q1@client.test>', $sent['text']);
        $this->assertStringContainsString('Subject: Re: Question', $sent['text']);
        $thread = $this->threads()['Question'];
        $this->assertFalse($thread->isOpen());
        $this->assertSame('admin', $thread->getOwner()?->getUserIdentifier());

        // The copy in the folder with sent messages is the same message
        $this->assertCount(1, glob($this->mailFolder.'/Sent/*.eml') ?: []);
        $this->assertSame(0, $this->sync($mailbox));
        $messages = $this->em->getRepository(MailMessage::class)->findBy([], ['id' => 'ASC']);
        $this->assertCount(2, $messages);
        $this->assertSame('Sent', $messages[1]->getFolder());

        $this->client->request('GET', self::INBOX.'/message/'.$messages[1]->getId().'/attachment/0');
        $this->assertResponseIsSuccessful();
        $this->assertSame('our prices', $this->client->getResponse()->getContent());
        $this->assertSame('application/octet-stream', $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->putMail(2, 'q2@client.test', 'Anna <anna@client.test>', 'Re: Question', 'Deal!', ['In-Reply-To' => '<'.$messages[1]->getMessageId().'>'], date: 'now');
        $this->assertSame(1, $this->sync($mailbox));
        $this->assertTrue($this->threads()['Question']->isOpen());
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('getWrongAnswers')]
    public function testWrongAnswerIsNotSentAndNotLost(array $values, string $error): void
    {
        $mailbox = $this->createMailbox();
        $this->putMail(1, 'q1@client.test', 'anna@client.test', 'Question', 'How much?');
        $this->sync($mailbox);
        $form = $this->openThread('Question')->filter('#thread-reply')->form();

        $page = $this->client->request('POST', $form->getUri(), $values + ['text' => 'My long answer'] + $form->getPhpValues());
        $this->assertStringContainsString($error, $page->text());
        $this->assertSame($values['text'] ?? 'My long answer', $page->filter('#reply-text')->text());
        $this->assertNull($this->sentMail());
        $this->assertSame(1, $this->em->getRepository(MailMessage::class)->count([]));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function getWrongAnswers(): iterable
    {
        yield 'no text' => [['text' => ''], 'Write something first.'];
        yield 'wrong copy' => [['cc' => 'nobody'], 'Not an email address: nobody'];
        yield 'refused by the server' => [['cc' => 'refused@client.test'], 'The answer was not sent.'];
        yield 'old page' => [['_token' => 'old'], 'expired'];
    }

    public function testNewDealFromAMessage(): void
    {
        $mailbox = $this->createMailbox();
        $this->putMail(1, 'q1@client.test', 'Anna Nowak <anna@client.test>', 'New shop', 'We need a shop.');
        $this->putMail(2, 'q2@client.test', 'Anna Nowak <anna@client.test>', 'Another thing', 'And a blog.');
        $stage = $this->stage($this->createPipeline(), 'Lead');
        $this->em->flush();
        $this->sync($mailbox);

        $page = $this->client->submit($this->openThread('New shop')->filter('#thread-deal')->form());
        $this->assertResponseIsSuccessful();
        $form = $page->selectButton('Save')->form();
        $this->assertSame('New shop', $form['deal[name]']->getValue());
        $page = $this->client->submit($form, ['deal[pipeline]' => (string) $stage->getPipeline()?->getId(), 'deal[stage]' => (string) $stage->getId()]);
        $this->assertSame('', $page->filter('.has-error')->text(''));

        $deal = $this->em->getRepository(Deal::class)->findOneBy(['name' => 'New shop']);
        $this->assertInstanceOf(Deal::class, $deal);
        $this->assertSame('anna@client.test', $deal->getContact()?->getEmail());
        $this->assertSame('Nowak', $deal->getContact()->getLastname());
        $threads = $this->threads();
        $this->assertSame($deal->getId(), $threads['New shop']->getDeal()?->getId());
        $this->assertSame($deal->getContact()->getId(), $threads['Another thing']->getContact()?->getId());

        // The next message of a person with one open deal belongs to it
        $this->putMail(3, 'q3@client.test', 'anna@client.test', 'Third thing', 'Hello');
        $this->sync($mailbox);
        $this->assertSame($deal->getId(), $this->threads()['Third thing']->getDeal()?->getId());

        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertStringContainsString('We need a shop.', $page->filter('#deal-timeline [data-type=email]')->last()->text());
    }

    public function testConversationsAreAssignedAndDone(): void
    {
        $mailbox   = $this->createMailbox();
        $colleague = $this->createUser('colleague', ['mautomic_crm:inbox' => ['enable']]);
        $this->createUser('outsider', self::OWN);
        $this->putMail(1, 'a@client.test', 'a@client.test', 'First', '1');
        $this->putMail(2, 'b@client.test', 'b@client.test', 'Second', '2');
        $this->sync($mailbox);

        $page = $this->openThread('First');
        $this->assertStringNotContainsString('Outsider', $page->filter('#thread-save')->text());
        $form = $page->filter('#thread-save')->form();
        $form['mail_thread[owner]'] = (string) $colleague->getId();
        $this->client->submit($form);
        $this->assertSame($colleague->getId(), $this->threads()['First']->getOwner()?->getId());
        $this->assertSame(1, $this->em->getRepository(Notification::class)->count(['user' => $colleague->getId(), 'type' => 'mautomic_crm']));
        $this->assertSame(['Second'], $this->subjects($this->client->request('GET', self::INBOX.'?show=unassigned')));

        $page = $this->client->request('GET', self::INBOX);
        $form = $page->filter('#inbox-list')->form();
        $this->client->request('POST', $form->getUri(), ['ids' => array_map(static fn (MailThread $thread): ?int => $thread->getId(), array_values($this->threads()))] + $form->getPhpValues());
        $this->assertSame([], $this->subjects($this->client->request('GET', self::INBOX)));
        $this->assertCount(2, $this->subjects($this->client->request('GET', self::INBOX.'?show=done')));
        $this->assertSame(['Second'], $this->subjects($this->client->request('GET', self::INBOX.'?search=b@client')));

        $this->loginAs($colleague);
        $this->client->request('GET', self::INBOX.'?show=mine');
        $this->assertResponseIsSuccessful();
    }

    public function testOthersSeeOnlyTheMessagesOfTheirDeals(): void
    {
        $mailbox = $this->createMailbox();
        $user    = $this->createUser('salesperson', self::OWN);
        $this->putMail(1, 'a@client.test', 'a@client.test', 'Private', 'Not for everybody');
        $this->sync($mailbox);
        $threadId = $this->threads()['Private']->getId();
        $message  = $this->em->getRepository(MailMessage::class)->findOneBy([]);

        $this->loginAs($user);
        foreach (['', '/conversation/'.$threadId, '/message/'.$message->getId().'/attachment/0'] as $url) {
            $this->client->request('GET', self::INBOX.$url);
            $this->assertResponseStatusCodeSame(403);
        }
        foreach (['/sync', '/status', '/conversation/'.$threadId.'/reply', '/conversation/'.$threadId.'/save', '/conversation/'.$threadId.'/deal'] as $url) {
            $this->client->request('POST', self::INBOX.$url);
            $this->assertResponseStatusCodeSame(403);
        }

        $deal = $this->createDeal('Their deal', $this->createPipeline(), owner: $this->em->find(User::class, $user->getId()));
        $this->em->flush();
        $thread = $this->em->find(MailThread::class, $threadId);
        $thread->setDeal($deal);
        $this->em->persist($thread);
        $this->em->flush();
        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$deal->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Not for everybody', $page->filter('#deal-timeline')->text());
        $this->assertStringNotContainsString('Open the conversation', $page->filter('#deal-timeline')->text());
    }

    public function testPageReadsTheMailbox(): void
    {
        $this->createMailbox();
        $this->putMail(1, 'a@client.test', 'a@client.test', 'Hello', 'Hi');
        $page = $this->client->request('GET', self::INBOX);
        $url  = (string) $page->filter('#crm-inbox')->attr('data-sync');

        $this->client->request('POST', $url, ['_token' => 'wrong']);
        $this->assertResponseStatusCodeSame(400);
        $this->client->request('POST', $url, ['_token' => $page->filter('#crm-inbox')->attr('data-token')]);
        $this->assertSame(['new' => 1, 'more' => false], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testCommandReportsWhatIsWrong(): void
    {
        $this->createMailbox();
        $this->putMail(1, 'a@client.test', 'a@client.test', 'Hello', 'Hi');
        $this->assertStringContainsString('1 new message', $this->testSymfonyCommand('mautomic:mailboxes:sync')->getDisplay());

        $this->em->getConnection()->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'mautomic_mailboxes SET imap_port = 1');
        $this->em->clear();
        $tester = $this->testSymfonyCommand('mautomic:mailboxes:sync');
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('No connection to 127.0.0.1', $this->client->request('GET', self::INBOX)->filter('.alert-warning')->text());
    }

    /**
     * @return string[]
     */
    private function subjects(Crawler $page): array
    {
        $this->assertResponseIsSuccessful();

        return $page->filter('.crm-inbox__subject')->each(static fn (Crawler $subject): string => $subject->text());
    }

    private function openThread(string $subject): Crawler
    {
        $page = $this->client->request('GET', self::INBOX.'/conversation/'.$this->threads()[$subject]->getId());
        $this->assertResponseIsSuccessful();

        return $page;
    }
}
