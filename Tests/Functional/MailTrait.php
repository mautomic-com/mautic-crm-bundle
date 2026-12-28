<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional;

use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Mail\MailboxSync;
use MauticPlugin\MautomicCrmBundle\Mail\MailConnection;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A mailbox on a real, tiny mail server (Tests/Fixtures/mail-server.php), for functional tests.
 */
trait MailTrait
{
    private string $mailFolder;

    private Process $mailServer;

    /** @var array{imap: int, smtp: int} */
    private array $mailPorts;

    private function startMailServer(): void
    {
        $this->mailFolder = sys_get_temp_dir().'/crm-mail-'.bin2hex(random_bytes(4));
        mkdir($this->mailFolder);
        $this->mailServer = new Process([PHP_BINARY, __DIR__.'/../Fixtures/mail-server.php', $this->mailFolder], timeout: 120);
        $this->mailServer->start();

        for ($i = 0; $i < 100 && !is_file($this->mailFolder.'/ports.json'); ++$i) {
            usleep(50000);
        }
        $this->assertFileExists($this->mailFolder.'/ports.json', $this->mailServer->getErrorOutput());
        $this->mailPorts = json_decode((string) file_get_contents($this->mailFolder.'/ports.json'), true);
    }

    private function stopMailServer(): void
    {
        $this->mailServer->stop(1);
        (new Filesystem())->remove($this->mailFolder);
    }

    private function createMailbox(): Mailbox
    {
        $mailbox = (new Mailbox())
            ->setName('Sales')
            ->setEmail('sales@example.com')
            ->setImapHost('127.0.0.1')
            ->setImapPort($this->mailPorts['imap'])
            ->setImapSecurity(Mailbox::NONE)
            ->setSmtpHost('127.0.0.1')
            ->setSmtpPort($this->mailPorts['smtp'])
            ->setSmtpSecurity(Mailbox::NONE)
            ->setSince(new \DateTime('-30 days'));
        $mailbox->setDateAdded(new \DateTime());
        static::getContainer()->get(MailConnection::class)->setPassword($mailbox, 'secret');
        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }

    /**
     * @param array<string, string> $headers
     */
    private function putMail(int $uid, string $id, string $from, string $subject, string $text, array $headers = [], string $folder = 'INBOX', string $date = '-1 hour'): void
    {
        $headers += [
            'From'         => $from,
            'To'           => 'sales@example.com',
            'Subject'      => $subject,
            'Date'         => (new \DateTime($date))->format(\DATE_RFC2822),
            'Message-ID'   => "<{$id}>",
            'Content-Type' => 'text/plain; charset=utf-8',
        ];
        $lines = array_map(static fn (string $name, string $value): string => "{$name}: {$value}", array_keys($headers), $headers);
        file_put_contents("{$this->mailFolder}/{$folder}/{$uid}.eml", str_replace("\n", "\r\n", implode("\n", $lines)."\n\n{$text}\n"));
    }

    private function sync(Mailbox $mailbox): ?int
    {
        $this->em->clear();
        $mailbox = $this->em->find(Mailbox::class, $mailbox->getId());
        $new     = static::getContainer()->get(MailboxSync::class)->sync($mailbox, 20);
        $this->em->clear();

        return $new;
    }

    /**
     * @return array<string, MailThread> by subject
     */
    private function threads(): array
    {
        $this->em->clear();
        $threads = [];
        foreach ($this->em->getRepository(MailThread::class)->findBy([], ['id' => 'ASC']) as $thread) {
            $threads[$thread->getSubject()] = $thread;
        }

        return $threads;
    }

    /**
     * @return array{text: string, to: string[]}|null the last message that was sent
     */
    private function sentMail(): ?array
    {
        $files = glob($this->mailFolder.'/smtp/*.eml') ?: [];
        natsort($files);
        $file = end($files);

        return false === $file ? null : [
            'text' => (string) file_get_contents($file),
            'to'   => explode("\n", (string) file_get_contents(substr($file, 0, -4).'.to')),
        ];
    }
}
