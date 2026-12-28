<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Mail;

use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailMessageTest extends TestCase
{
    #[DataProvider('getTexts')]
    public function testEarlierMessagesAreSeparate(string $text, string $new, string $quote): void
    {
        $message = self::message(new MailThread(new Mailbox(), 'Hello', 'anna@client.test'), $text);

        $this->assertSame($new, $message->getNewText());
        $this->assertSame($quote, $message->getQuotedText());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function getTexts(): iterable
    {
        yield 'nothing repeated' => ["Hi,\n\nhow are you?", "Hi,\n\nhow are you?", ''];
        yield 'Gmail' => ["Yes\n\nOn Mon, 7 Dec 2026 at 10:00, Sales <sales@example.com> wrote:\n\n> Coming?\n> Bye", 'Yes', "On Mon, 7 Dec 2026 at 10:00, Sales <sales@example.com> wrote:\n\n> Coming?\n> Bye"];
        yield 'Outlook' => ["Tak\n\nOd: Sales <sales@example.com>\nWysłano: 7 grudnia 2026\nDo: Anna\n\nBędziesz?", 'Tak', "Od: Sales <sales@example.com>\nWysłano: 7 grudnia 2026\nDo: Anna\n\nBędziesz?"];
        yield 'answers between the lines' => ["> Coming?\nYes\n> When?\nAt 10", "> Coming?\nYes\n> When?\nAt 10", ''];
        yield 'only a quote' => ['> Coming?', '> Coming?', ''];
    }

    public function testNewMessageOpensTheConversation(): void
    {
        $mailbox = new Mailbox();
        $mailbox->setDateAdded(new \DateTime('-1 day'));
        $thread = new MailThread($mailbox, 'Hello', 'anna@client.test');

        $thread->addMessage(self::message($thread, 'Old', sentAt: '-30 days'));
        $this->assertFalse($thread->isOpen(), 'Long before the mailbox was connected');

        $thread->addMessage(self::message($thread, 'New'));
        $this->assertTrue($thread->isOpen());
        $this->assertFalse($thread->isRead());

        $thread->setOpen(false);
        $thread->addMessage(self::message($thread, 'Late', sentAt: '-2 days'));
        $this->assertFalse($thread->isOpen(), 'An older message that came late');
        $this->assertSame('New', $thread->getSnippet());

        $thread->addMessage(self::message($thread, 'Our answer', isOurs: true));
        $this->assertFalse($thread->isOpen());
        $this->assertTrue($thread->isAnswered());
    }

    private static function message(MailThread $thread, string $text, bool $isOurs = false, string $sentAt = 'now'): MailMessage
    {
        $person = ['name' => 'Anna', 'email' => 'anna@client.test'];

        return new MailMessage($thread, 'id@client.test', $isOurs, $person, [], [], $person, 'Hello', $text, [], new \DateTime($sentAt));
    }
}
