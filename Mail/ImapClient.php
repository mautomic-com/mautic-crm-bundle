<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The few commands of IMAP (RFC 3501) that the CRM needs. It opens folders read-only and never marks messages as read.
 *
 * Mautic's own mailbox classes use PHP's imap extension, which can only sign in with a password. This one can also sign in
 * with a token, which Microsoft requires.
 */
#[Exclude]
final class ImapClient
{
    private const MAX_LINE = 1048576;

    /** @var resource */
    private $stream;

    private int $lastTag = 0;

    /**
     * @param string $security ssl, tls (STARTTLS) or none
     */
    public function __construct(private readonly string $host, int $port, string $security, private readonly int $timeout = 15)
    {
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        $error   = '';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $stream = stream_socket_client(sprintf('%s://%s:%d', 'ssl' === $security ? 'ssl' : 'tcp', $host, $port), $code, $reason, $timeout, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if (false === $stream) {
            // Without a code the connection was made, and then encryption failed
            throw new MailException('ssl' === $security && 0 === $code ? MailException::SECURITY : MailException::CONNECT, $host, $reason ?: $error);
        }

        $this->stream = $stream;
        stream_set_timeout($stream, $timeout);
        if (!str_starts_with($this->readLine(), '* ')) {
            throw new MailException(MailException::ANSWER, $host);
        }

        if ('tls' === $security) {
            $this->command('STARTTLS');
            if (true !== @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new MailException(MailException::SECURITY, $host);
            }
        }
    }

    public function login(string $username, #[\SensitiveParameter] string $password): void
    {
        $this->signIn('LOGIN', [$username, $password]);
    }

    public function loginWithToken(string $username, #[\SensitiveParameter] string $token): void
    {
        $this->signIn('AUTHENTICATE XOAUTH2 '.base64_encode("user={$username}\1auth=Bearer {$token}\1\1"));
    }

    /**
     * @param string[] $arguments
     */
    private function signIn(#[\SensitiveParameter] string $command, #[\SensitiveParameter] array $arguments = []): void
    {
        try {
            $this->command($command, $arguments);
        } catch (MailException $e) {
            if (MailException::ANSWER !== $e->getMessage() || '' === $e->detail) {
                throw $e;
            }
            throw new MailException(MailException::LOGIN, $this->host, $e->detail);
        }
    }

    /**
     * @return list<array{name: string, flags: string[]}> names as the server writes them
     */
    public function getFolders(): array
    {
        $folders = [];
        foreach ($this->command('LIST', ['', '*']) as $answer) {
            if (1 !== preg_match('/^\* LIST \(([^)]*)\) (?:"(?:\\\\.|[^"])*"|NIL) (.+)$/s', $answer['line'], $match)) {
                continue;
            }
            $name = $answer['literals'][0] ?? $match[2];
            if (str_starts_with($name, '"')) {
                $name = stripslashes(substr($name, 1, -1));
            }
            $folders[] = ['name' => $name, 'flags' => array_map(strtolower(...), preg_split('/ /', $match[1], -1, PREG_SPLIT_NO_EMPTY) ?: [])];
        }

        return $folders;
    }

    /**
     * @return int its UIDVALIDITY: with another one than before, the numbers of the messages mean something else
     */
    public function open(string $folder): int
    {
        $validity = 0;
        foreach ($this->command('EXAMINE', [$folder]) as $answer) {
            if (1 === preg_match('/\[UIDVALIDITY (\d+)\]/i', $answer['line'], $match)) {
                $validity = (int) $match[1];
            }
        }

        return $validity;
    }

    /**
     * @return int[] ascending
     */
    public function findSince(\DateTimeInterface $date): array
    {
        return $this->search('SINCE '.$date->format('j-M-Y'));
    }

    /**
     * @return int[] ascending
     */
    public function findAfter(int $uid): array
    {
        // "5:*" also matches the last message when its number is lower
        return array_values(array_filter($this->search(sprintf('UID %d:*', $uid + 1)), static fn (int $found): bool => $found > $uid));
    }

    public function getSize(int $uid): int
    {
        foreach ($this->command(sprintf('UID FETCH %d (UID RFC822.SIZE)', $uid)) as $answer) {
            if (1 === preg_match('/RFC822\.SIZE (\d+)/i', $answer['line'], $match)) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    /**
     * @param int|null $bytes only the beginning of the message
     *
     * @return string|null null when the message is gone
     */
    public function fetch(int $uid, ?int $bytes = null): ?string
    {
        $part = null === $bytes ? '' : "<0.{$bytes}>";
        foreach ($this->command("UID FETCH {$uid} (UID BODY.PEEK[]{$part})") as $answer) {
            if (1 === preg_match('/^\* \d+ FETCH /i', $answer['line']) && str_contains(strtoupper($answer['line']), 'BODY[]') && [] !== $answer['literals']) {
                return $answer['literals'][0];
            }
        }

        return null;
    }

    /**
     * Saves a copy, already marked as read.
     */
    public function append(string $folder, string $message): void
    {
        $this->command('APPEND', [$folder], ' (\\Seen)', $message);
    }

    public function close(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (MailException) {
            // It is closed anyway
        }
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * @return int[]
     */
    private function search(string $criteria): array
    {
        $uids = [];
        foreach ($this->command('UID SEARCH '.$criteria) as $answer) {
            if (1 === preg_match('/^\* SEARCH([ \d]*)/i', $answer['line'], $match)) {
                $uids = [...$uids, ...array_map(intval(...), preg_split('/ /', $match[1], -1, PREG_SPLIT_NO_EMPTY) ?: [])];
            }
        }
        sort($uids);

        return $uids;
    }

    /**
     * @param string[] $arguments
     *
     * @return list<array{line: string, literals: string[]}> what the server answered before "OK"
     */
    private function command(string $command, array $arguments = [], string $options = '', ?string $message = null): array
    {
        $tag  = 'C'.++$this->lastTag;
        $line = "{$tag} {$command}";
        foreach ($arguments as $argument) {
            if (1 === preg_match('/^[\x20-\x7e]*$/', $argument)) {
                $line .= ' "'.addcslashes($argument, '"\\').'"';
            } else {
                $line = $this->writeLiteral($line, $argument);
            }
        }
        $line .= $options;
        if (null !== $message) {
            $line = $this->writeLiteral($line, $message);
        }
        $this->write($line."\r\n");

        $answers = [];
        while (true) {
            $answer = $this->readAnswer();
            if (str_starts_with($answer['line'], '+')) {
                // Google explains here why it refuses a token, and waits for an empty line before it says "NO"
                $this->write("\r\n");
                continue;
            }
            if (str_starts_with($answer['line'], $tag.' ')) {
                if (1 !== preg_match('/^\S+ OK/i', $answer['line'])) {
                    throw new MailException(MailException::ANSWER, $this->host, trim((string) preg_replace('/^\S+ (NO|BAD) (\[[^\]]*\] )?/i', '', $answer['line'])));
                }

                return $answers;
            }
            $answers[] = $answer;
        }
    }

    /**
     * Text that can't be in quotes: its length first, and the text after the server says "+".
     *
     * @return string the beginning of the rest of the line
     */
    private function writeLiteral(string $line, string $text): string
    {
        $this->write(sprintf("%s {%d}\r\n", $line, strlen($text)));
        while (!str_starts_with($answer = $this->readLine(), '+')) {
            if (!str_starts_with($answer, '* ')) {
                throw new MailException(MailException::ANSWER, $this->host, $answer);
            }
        }
        $this->write($text);

        return '';
    }

    /**
     * One answer of the server. Where the line has a literal, the text of the literal is left out of it.
     *
     * @return array{line: string, literals: string[]}
     */
    private function readAnswer(): array
    {
        $answer = ['line' => '', 'literals' => []];
        while (true) {
            $line = $this->readLine();
            if (1 !== preg_match('/\{(\d+)\}$/', $line, $match)) {
                $answer['line'] .= $line;

                return $answer;
            }
            $answer['line'] .= substr($line, 0, -strlen($match[0]));
            $answer['literals'][] = $this->readBytes((int) $match[1]);
        }
    }

    private function readLine(): string
    {
        $line = '';
        do {
            $part = fgets($this->stream, 65536);
            if (false === $part || strlen($line) > self::MAX_LINE) {
                throw new MailException(MailException::ANSWER, $this->host);
            }
            $line .= $part;
        } while (!str_ends_with($line, "\n"));

        return rtrim($line, "\r\n");
    }

    private function readBytes(int $length): string
    {
        $text = '';
        while (strlen($text) < $length) {
            $part = fread($this->stream, min(1048576, $length - strlen($text)));
            if (false === $part || '' === $part) {
                throw new MailException(MailException::ANSWER, $this->host);
            }
            $text .= $part;
        }

        return $text;
    }

    private function write(string $text): void
    {
        for ($sent = 0; $sent < strlen($text); $sent += $bytes) {
            $bytes = @fwrite($this->stream, substr($text, $sent, 1048576));
            if (false === $bytes || 0 === $bytes) {
                throw new MailException(MailException::ANSWER, $this->host);
            }
        }
    }
}
