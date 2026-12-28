<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

/**
 * Reads a raw message (RFC 5322 and MIME). Mail from the wild is often broken, so everything here gives a result
 * instead of an error.
 */
final class MailParser
{
    private const MAX_TEXT  = 500000;
    private const MAX_DEPTH = 10;

    public function __construct(private readonly HtmlToText $htmlToText)
    {
    }

    public function parse(string $raw): ParsedMail
    {
        [$headers, $body] = self::split($raw);
        [$text, $files]   = $this->readPart($headers, $body, 0);

        preg_match_all('/<([^<>\s]+)>/', self::header($headers, 'references'), $references);
        preg_match_all('/<([^<>\s]+)>/', self::header($headers, 'in-reply-to'), $inReplyTo);
        $id = trim(self::header($headers, 'message-id'), " \t<>");

        return new ParsedMail(
            '' === $id ? null : $id,
            array_values(array_unique([...$inReplyTo[1], ...array_reverse($references[1])])),
            self::addresses(self::header($headers, 'from'))[0] ?? null,
            self::addresses(self::header($headers, 'reply-to'))[0] ?? null,
            self::addresses(self::header($headers, 'to')),
            self::addresses(self::header($headers, 'cc')),
            self::decodeWords(self::header($headers, 'subject')),
            self::date(self::header($headers, 'date')),
            self::cleanText($text),
            $files,
        );
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{string, list<array{name: string, type: string, size: int, content: string}>} the text and the attachments
     */
    private function readPart(array $headers, string $body, int $depth): array
    {
        [$type, $parameters]      = self::parameters(self::header($headers, 'content-type') ?: 'text/plain');
        [$disposition, $settings] = self::parameters(self::header($headers, 'content-disposition'));
        $boundary                 = $parameters['boundary'] ?? '';

        if (str_starts_with($type, 'multipart/') && '' !== $boundary && $depth < self::MAX_DEPTH) {
            $texts = $files = [];
            foreach (self::splitParts($body, $boundary) as $part) {
                [$partHeaders, $partBody] = self::split($part);
                [$text, $partFiles]       = $this->readPart($partHeaders, $partBody, $depth + 1);
                $files                    = [...$files, ...$partFiles];
                if ('' !== $text) {
                    $texts[] = $text;
                }
            }

            // Alternatives say the same, the plainest one first. Other parts follow each other.
            return ['multipart/alternative' === $type ? $texts[0] ?? '' : implode("\n\n", $texts), $files];
        }

        $content = match (strtolower(trim(self::header($headers, 'content-transfer-encoding')))) {
            'base64'           => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
        $name = trim(self::decodeWords($settings['filename'] ?? $parameters['name'] ?? ''));

        if ('attachment' !== $disposition && '' === $name && in_array($type, ['text/plain', 'text/html'], true)) {
            $text = self::toUtf8($content, $parameters['charset'] ?? '');

            return [trim('text/html' === $type ? $this->htmlToText->convert($text) : $text), []];
        }

        if ('' === $name) {
            $name = 'message/rfc822' === $type ? 'message.eml' : 'attachment';
        }

        return ['', [[
            'name'    => mb_substr((string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '_', $name), 0, 191),
            'type'    => $type,
            'size'    => strlen($content),
            'content' => $content,
        ]]];
    }

    /**
     * @return array{array<string, string>, string} headers by their name in small letters, and the body
     */
    private static function split(string $raw): array
    {
        $raw = ltrim($raw, "\r\n");
        preg_match('/\r?\n\r?\n/', $raw, $match, PREG_OFFSET_CAPTURE);
        $end  = $match[0][1] ?? strlen($raw);
        $head = preg_replace('/\r?\n[ \t]+/', ' ', substr($raw, 0, $end));

        $headers = [];
        foreach (preg_split('/\r?\n/', (string) $head) ?: [] as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower(trim($name))] ??= trim($value);
        }

        return [$headers, isset($match[0]) ? substr($raw, $end + strlen($match[0][0])) : ''];
    }

    /**
     * @return string[]
     */
    private static function splitParts(string $body, string $boundary): array
    {
        $parts = preg_split('/(?:^|\r?\n)--'.preg_quote($boundary, '/').'(?=--|[ \t]*\r?\n|$)/', $body) ?: [];
        array_shift($parts);

        $found = [];
        foreach ($parts as $part) {
            if (str_starts_with($part, '--')) {
                break;
            }
            // A part without headers begins with an empty line
            $part    = (string) preg_replace('/^[ \t]*\r?\n/', '', $part, 1);
            $found[] = 1 === preg_match('/^\r?\n/', $part) ? "Content-Type: text/plain\n".$part : $part;
        }

        return $found;
    }

    /**
     * "text/plain; charset=utf-8" as the value and its parameters. Long and non-English ones are written in pieces (RFC 2231).
     *
     * @return array{string, array<string, string>}
     */
    private static function parameters(string $header): array
    {
        preg_match('/^[^;]*/', $header, $value);
        preg_match_all('/;\s*([^\s=;]+)\s*=\s*("(?:\\\\.|[^"\\\\])*"|[^;]*)/', $header, $matches, PREG_SET_ORDER);

        $parameters = $pieces = [];
        foreach ($matches as [, $name, $text]) {
            $text = trim($text);
            if (str_starts_with($text, '"')) {
                $text = (string) preg_replace('/\\\\(.)/', '$1', trim($text, '"'));
            }
            if (1 === preg_match('/^([^*]+)\*(?:(\d+)(\*?))?$/', strtolower($name), $match)) {
                $isEncoded                               = '' === ($match[2] ?? '') || '*' === ($match[3] ?? '');
                $pieces[$match[1]][(int) ($match[2] ?? 0)] = [$text, $isEncoded];
            } else {
                $parameters[strtolower($name)] ??= $text;
            }
        }

        foreach ($pieces as $name => $texts) {
            ksort($texts);
            $charset = '';
            $whole   = '';
            foreach ($texts as $number => [$text, $isEncoded]) {
                if ($isEncoded && $number === array_key_first($texts) && 2 === substr_count($text, "'")) {
                    [$charset, , $text] = explode("'", $text, 3);
                }
                $whole .= $isEncoded ? rawurldecode($text) : $text;
            }
            $parameters[$name] = self::toUtf8($whole, $charset);
        }

        return [strtolower(trim($value[0] ?? '')), $parameters];
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    private static function addresses(string $header): array
    {
        $addresses = [];
        preg_match_all('/(?:"(?:\\\\.|[^"\\\\])*"|<[^>]*>|[^,;"<])+/', $header, $matches);
        foreach ($matches[0] as $text) {
            // "Team: a@example.com, b@example.com;" is a group
            $text = (string) preg_replace('/^[^"<@:]*:/', '', $text);
            if (1 === preg_match('/^(.*)<\s*([^<>\s]+@[^<>\s]+)\s*>/s', $text, $match)) {
                $name = trim(self::decodeWords((string) preg_replace('/\\\\(.)/', '$1', trim(trim($match[1]), '"'))), " '\"");
                $addresses[] = ['name' => mb_substr($name, 0, 191), 'email' => self::cleanAddress($match[2])];
            } elseif (1 === preg_match('/[^\s<>()"]+@[^\s<>()"]+/', $text, $match)) {
                $addresses[] = ['name' => '', 'email' => self::cleanAddress($match[0])];
            }
        }

        return $addresses;
    }

    private static function cleanAddress(string $address): string
    {
        return mb_substr(mb_strtolower(self::toUtf8($address, '')), 0, 191);
    }

    private static function date(string $header): ?\DateTimeImmutable
    {
        try {
            // The zone is often repeated as a comment: +0100 (CET)
            $date = new \DateTimeImmutable(trim((string) preg_replace('/\([^)]*\)/', '', $header)) ?: 'invalid');
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, string> $headers
     */
    private static function header(array $headers, string $name): string
    {
        return $headers[$name] ?? '';
    }

    /**
     * =?utf-8?B?...?= in headers.
     */
    private static function decodeWords(string $text): string
    {
        // Some programs cut a letter in half between two words of the same kind, so join them first
        $text = (string) preg_replace('/\?=\s+=\?/', '?==?', $text);
        $text = (string) preg_replace_callback(
            '/(?:=\?[^?]+\?[bBqQ]\?[^?]*\?=)+/',
            static function (array $match): string {
                preg_match_all('/=\?([^?*]+)(?:\*[^?]*)?\?([bBqQ])\?([^?]*)\?=/', $match[0], $words, PREG_SET_ORDER);
                $result  = $bytes = '';
                $charset = null;
                foreach ($words as [, $wordCharset, $encoding, $word]) {
                    if (null !== $charset && 0 !== strcasecmp($charset, $wordCharset)) {
                        $result .= self::toUtf8($bytes, $charset);
                        $bytes = '';
                    }
                    $charset = $wordCharset;
                    $bytes .= 'b' === strtolower($encoding) ? base64_decode($word) : quoted_printable_decode(str_replace('_', ' ', $word));
                }

                return $result.self::toUtf8($bytes, (string) $charset);
            },
            $text
        );

        return trim((string) preg_replace('/\s+/u', ' ', self::toUtf8($text, '')));
    }

    private static function toUtf8(string $text, string $charset): string
    {
        $charset = strtolower(trim($charset, " \"'"));
        if (mb_check_encoding($text, 'UTF-8') && in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            return $text;
        }

        // Windows programs often say iso-8859-1 or nothing and send their own charset
        $charset = ['' => 'windows-1252', 'utf8' => 'utf-8', 'us-ascii' => 'windows-1252', 'ascii' => 'windows-1252', 'iso-8859-1' => 'windows-1252'][$charset] ?? $charset;
        if ('utf-8' !== $charset && 1 === preg_match('/^[a-z0-9_:.-]+$/', $charset)) {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
            if (false !== $converted && mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }
        }

        return mb_scrub($text, 'UTF-8');
    }

    private static function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{a0}"], ["\n", "\n", ' '], $text);
        $text = (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x{200b}\x{feff}]/u', '', $text);
        $text = (string) preg_replace(['/[ \t]+$/mu', '/\n{3,}/'], ['', "\n\n"], $text);

        return trim(mb_substr($text, 0, self::MAX_TEXT));
    }
}
