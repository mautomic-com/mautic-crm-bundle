<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Mail;

use MauticPlugin\MautomicCrmBundle\Mail\HtmlToText;
use MauticPlugin\MautomicCrmBundle\Mail\MailParser;
use MauticPlugin\MautomicCrmBundle\Mail\ParsedMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MailParserTest extends TestCase
{
    public function testAMessageWithEverything(): void
    {
        $email = (new Email())
            ->from(new Address('Anna@Example.com', 'Żółć, Anna'))
            ->to(new Address('sales@example.org', 'Sales "Team"'), 'second@example.org')
            ->cc('boss@example.com')
            ->replyTo('anna.private@example.com')
            ->subject('Zapytanie ofertowe: sklep internetowy dla małej firmy z Gdańska, prośba o wycenę')
            ->date(new \DateTimeImmutable('2026-12-01 10:00:00 +0100'))
            ->text("Dzień dobry,\n\nproszę o ofertę.")
            ->html('<p>Dzień dobry,</p><p>proszę o <b>ofertę</b>.</p>')
            ->attach('%PDF', 'Specyfikacja – zażółć gęślą jaźń i jeszcze dłuższa nazwa pliku.pdf', 'application/pdf');
        $email->getHeaders()->addIdHeader('Message-ID', 'three@example.com');
        $email->getHeaders()->addIdHeader('In-Reply-To', 'two@example.com');
        $email->getHeaders()->addIdHeader('References', ['one@example.com', 'two@example.com']);

        $mail = $this->parse($email->toString());

        $this->assertSame('three@example.com', $mail->id);
        $this->assertSame(['two@example.com', 'one@example.com'], $mail->references);
        $this->assertSame(['name' => 'Żółć, Anna', 'email' => 'anna@example.com'], $mail->from);
        $this->assertSame('anna.private@example.com', $mail->replyTo['email'] ?? null);
        $this->assertSame([['name' => 'Sales "Team', 'email' => 'sales@example.org'], ['name' => '', 'email' => 'second@example.org']], $mail->to);
        $this->assertSame('boss@example.com', $mail->cc[0]['email']);
        $this->assertSame('Zapytanie ofertowe: sklep internetowy dla małej firmy z Gdańska, prośba o wycenę', $mail->subject);
        $this->assertSame('2026-12-01 09:00:00', $mail->date?->format('Y-m-d H:i:s'));
        $this->assertSame("Dzień dobry,\n\nproszę o ofertę.", $mail->text);
        $this->assertCount(1, $mail->attachments);
        $this->assertSame('Specyfikacja – zażółć gęślą jaźń i jeszcze dłuższa nazwa pliku.pdf', $mail->attachments[0]['name']);
        $this->assertSame(['application/pdf', 4, '%PDF'], [$mail->attachments[0]['type'], $mail->attachments[0]['size'], $mail->attachments[0]['content']]);
    }

    #[DataProvider('getCharsets')]
    public function testOldCharsets(string $charset, string $sent): void
    {
        $mail = $this->parse("From: a@example.com\nSubject: =?{$charset}?B?".base64_encode($sent)."?=\nContent-Type: text/plain; charset=\"{$charset}\"\nContent-Transfer-Encoding: 8bit\n\n{$sent}");

        $this->assertSame('Zażółć', $mail->subject);
        $this->assertSame('Zażółć', $mail->text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getCharsets(): iterable
    {
        yield 'Latin 2' => ['ISO-8859-2', (string) iconv('UTF-8', 'ISO-8859-2', 'Zażółć')];
        yield 'Windows' => ['windows-1250', (string) iconv('UTF-8', 'WINDOWS-1250', 'Zażółć')];
        yield 'UTF-8' => ['utf-8', 'Zażółć'];
    }

    public function testBrokenMessagesStillGiveText(): void
    {
        $mail = $this->parse('');
        $this->assertSame([null, null, '', ''], [$mail->id, $mail->from, $mail->subject, $mail->text]);

        $mail = $this->parse("Subject: no body\nDate: yesterday-ish\nContent-Type: multipart/mixed; boundary=x\n\n--x\nContent-Type: text/plain; charset=unknown-1\n\nHello \xff there");
        $this->assertNull($mail->date);
        $this->assertStringStartsWith('Hello', $mail->text);
        $this->assertTrue(mb_check_encoding($mail->text, 'UTF-8'));
    }

    public function testAWordCutInTheMiddleOfALetter(): void
    {
        $bytes = 'Zażółć';
        $mail  = $this->parse('Subject: =?utf-8?B?'.base64_encode(substr($bytes, 0, 3))."?=\n =?utf-8?B?".base64_encode(substr($bytes, 3))."?= gęś\n\n");

        $this->assertSame('Zażółć gęś', $mail->subject);
    }

    public function testAnHtmlMessageWithAFooterKeepsBoth(): void
    {
        $mail = $this->parse("Content-Type: multipart/mixed; boundary=\"a b\"\n\n--a b\nContent-Type: text/html\n\n<p>The offer</p>\n--a b\n\nThe footer\n--a b--\nignored");

        $this->assertSame("The offer\n\nThe footer", $mail->text);
    }

    public function testAForwardedMessageIsAnAttachment(): void
    {
        $mail = $this->parse("Content-Type: multipart/mixed; boundary=x\n\n--x\nContent-Type: text/plain\n\nSee below\n--x\nContent-Type: message/rfc822\n\nSubject: inner\n\nInner text\n--x--");

        $this->assertSame('See below', $mail->text);
        $this->assertSame('message.eml', $mail->attachments[0]['name']);
        $this->assertStringContainsString('Inner text', $mail->attachments[0]['content']);
    }

    public function testNamesOfFilesAreSafe(): void
    {
        $mail = $this->parse("Content-Type: application/octet-stream\nContent-Disposition: attachment; filename=\"../../etc/passwd\"\n\nx");

        $this->assertSame('.._.._etc_passwd', $mail->attachments[0]['name']);
    }

    public function testHtmlBecomesText(): void
    {
        $html = '<html><head><title>T</title><style>p{color:red}</style></head><body><p>Dzień&nbsp;dobry,<br>zobacz <a href="https://example.com/oferta">ofertę</a> lub <a href="https://example.com/">example.com</a></p>'
            .'<ul><li>one</li><li>two</li></ul><script>alert(1)</script><img src="https://tracker.example.com/x.gif"><blockquote>earlier<br>message</blockquote></body></html>';

        $this->assertSame(
            "Dzień dobry,\nzobacz ofertę (https://example.com/oferta) lub example.com\n\n- one\n- two\n\n> earlier\n> message",
            $this->parse("Content-Type: text/html; charset=utf-8\n\n".$html)->text
        );
    }

    private function parse(string $raw): ParsedMail
    {
        return (new MailParser(new HtmlToText()))->parse($raw);
    }
}
