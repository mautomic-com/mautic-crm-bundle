<?php

declare(strict_types=1);

$root = $argv[1];
foreach (['INBOX', 'Sent', 'smtp'] as $folder) {
    @mkdir("{$root}/{$folder}", 0777, true);
}

$servers = [];
$ports   = [];
foreach (['imap', 'smtp'] as $kind) {
    $servers[$kind] = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
    $ports[$kind]   = (int) substr(strrchr((string) stream_socket_get_name($servers[$kind], false), ':'), 1);
}
file_put_contents("{$root}/ports.tmp", json_encode($ports));
rename("{$root}/ports.tmp", "{$root}/ports.json");

$clients = [];

$uids = static function (string $folder) use ($root): array {
    $uids = array_map(static fn (string $file): int => (int) basename($file, '.eml'), glob("{$root}/{$folder}/*.eml") ?: []);
    sort($uids);

    return $uids;
};

// The file "access" has the token that works now
$isTokenRight = static fn (string $answer): bool => base64_decode($answer) === "user=sales@example.com\1auth=Bearer ".@file_get_contents("{$root}/access")."\1\1";

$imap = static function (array &$client, string $line) use ($root, $uids, $isTokenRight): string {
    [$tag, $rest] = explode(' ', $line, 2) + [1 => ''];
    preg_match_all('/"((?:\\\\.|[^"\\\\])*)"/', $rest, $quoted);
    $quoted = array_map(stripslashes(...), $quoted[1]);
    $file   = static fn (int $uid): string => "{$root}/{$client['folder']}/{$uid}.eml";

    if (str_starts_with($rest, 'LOGIN')) {
        return 'secret' === ($quoted[1] ?? '') ? "{$tag} OK Logged in\r\n" : "{$tag} NO [AUTHENTICATIONFAILED] Wrong password\r\n";
    }
    if (1 === preg_match('/^AUTHENTICATE XOAUTH2 (\S+)$/', $rest, $match)) {
        if ($isTokenRight($match[1])) {
            return "{$tag} OK Logged in\r\n";
        }
        $client['refused'] = $tag;

        return '+ '.base64_encode('{"status":"400"}')."\r\n";
    }
    if (isset($client['refused'])) {
        $tag = $client['refused'];
        unset($client['refused']);

        return '' === $line ? "{$tag} NO [AUTHENTICATIONFAILED] Invalid credentials\r\n" : "{$tag} BAD Expected an empty line\r\n";
    }
    if (str_starts_with($rest, 'LIST')) {
        return "* LIST (\\HasNoChildren) \"/\" INBOX\r\n* LIST (\\HasNoChildren \\Sent) \"/\" \"Sent\"\r\n{$tag} OK Done\r\n";
    }
    if (str_starts_with($rest, 'EXAMINE')) {
        $client['folder'] = $quoted[0];
        $validity         = @file_get_contents("{$root}/validity") ?: '1';

        return '* '.count($uids($quoted[0]))." EXISTS\r\n* OK [UIDVALIDITY {$validity}] UIDs valid\r\n{$tag} OK [READ-ONLY] Done\r\n";
    }
    if (1 === preg_match('/^UID SEARCH (?:SINCE|UID (\d+):\*)/', $rest, $match)) {
        $all   = $uids($client['folder']);
        $found = isset($match[1]) ? array_filter($all, static fn (int $uid): bool => $uid >= (int) $match[1] || $uid === max($all)) : $all;

        return '* SEARCH '.implode(' ', $found)."\r\n{$tag} OK Done\r\n";
    }
    if (1 === preg_match('/^UID FETCH (\d+) \(UID (RFC822\.SIZE|BODY\.PEEK\[\](?:<0\.(\d+)>)?)/', $rest, $match)) {
        $text = (string) @file_get_contents($file((int) $match[1]));
        if ('RFC822.SIZE' === $match[2]) {
            return "* 1 FETCH (UID {$match[1]} RFC822.SIZE ".strlen($text).")\r\n{$tag} OK Done\r\n";
        }
        $text = isset($match[3]) ? substr($text, 0, (int) $match[3]) : $text;

        return '' === $text ? "{$tag} OK Done\r\n" : "* 1 FETCH (UID {$match[1]} BODY[]".(isset($match[3]) ? '<0>' : '').' {'.strlen($text)."}\r\n{$text})\r\n{$tag} OK Done\r\n";
    }
    if (1 === preg_match('/^APPEND .*\{(\d+)\}$/', $rest, $match)) {
        $client['literal'] = ['tag' => $tag, 'folder' => $quoted[0], 'length' => (int) $match[1]];

        return "+ Ready\r\n";
    }
    if (str_starts_with($rest, 'LOGOUT')) {
        $client['closed'] = true;

        return "* BYE\r\n{$tag} OK Bye\r\n";
    }

    return "{$tag} BAD Unknown command\r\n";
};

$smtp = static function (array &$client, string $line) use ($root, $uids, $isTokenRight): string {
    if (isset($client['data'])) {
        if ('.' !== $line) {
            $client['data'] .= (str_starts_with($line, '..') ? substr($line, 1) : $line)."\r\n";

            return '';
        }
        $number = 1 + max([0, ...$uids('smtp')]);
        file_put_contents("{$root}/smtp/{$number}.eml", $client['data']);
        file_put_contents("{$root}/smtp/{$number}.to", implode("\n", $client['to'] ?? []));
        unset($client['data'], $client['to']);

        return "250 Queued\r\n";
    }

    [$command, $argument] = explode(' ', $line, 2) + [1 => ''];
    switch (strtoupper($command)) {
        case 'EHLO':
            return "250-localhost\r\n250 AUTH PLAIN XOAUTH2\r\n";
        case 'AUTH':
            if (str_starts_with($argument, 'XOAUTH2 ')) {
                if (is_file("{$root}/smtp-off")) {
                    return "535 5.7.139 Authentication unsuccessful, SmtpClientAuthentication is disabled for the Tenant.\r\n";
                }

                return $isTokenRight(substr($argument, 8)) ? "235 Welcome\r\n" : "535 Wrong token\r\n";
            }

            return str_ends_with((string) base64_decode(substr($argument, 6)), "\0secret") ? "235 Welcome\r\n" : "535 Wrong password\r\n";
        case 'RCPT':
            if (str_contains($argument, 'refused@')) {
                return "550 No such person\r\n";
            }
            $client['to'][] = trim((string) preg_replace('/^TO:/i', '', $argument), '<> ');

            return "250 OK\r\n";
        case 'DATA':
            $client['data'] = '';

            return "354 Go on\r\n";
        case 'QUIT':
            $client['closed'] = true;

            return "221 Bye\r\n";
        default:
            return "250 OK\r\n";
    }
};

while (is_dir($root)) {
    $read  = [...array_values($servers), ...array_column($clients, 'stream')];
    $write = $except = null;
    if (!stream_select($read, $write, $except, 1)) {
        continue;
    }

    foreach ($servers as $kind => $server) {
        if (in_array($server, $read, true)) {
            $stream = stream_socket_accept($server);
            if (false !== $stream) {
                fwrite($stream, 'imap' === $kind ? "* OK Ready\r\n" : "220 Ready\r\n");
                $clients[] = ['stream' => $stream, 'kind' => $kind, 'buffer' => '', 'folder' => 'INBOX'];
            }
        }
    }

    foreach ($clients as $key => &$client) {
        if (!in_array($client['stream'], $read, true)) {
            continue;
        }
        $part = fread($client['stream'], 1048576);
        if (false === $part || '' === $part) {
            fclose($client['stream']);
            unset($clients[$key]);
            continue;
        }
        $client['buffer'] .= $part;

        while (true) {
            if (isset($client['literal'])) {
                $literal = $client['literal'];
                if (strlen($client['buffer']) < $literal['length']) {
                    break;
                }
                $number = 1 + max([0, ...$uids($literal['folder'])]);
                file_put_contents("{$root}/{$literal['folder']}/{$number}.eml", substr($client['buffer'], 0, $literal['length']));
                $client['buffer'] = ltrim(substr($client['buffer'], $literal['length']), "\r\n");
                unset($client['literal']);
                fwrite($client['stream'], "{$literal['tag']} OK Saved\r\n");
            }
            $end = strpos($client['buffer'], "\n");
            if (false === $end) {
                break;
            }
            $line             = rtrim(substr($client['buffer'], 0, $end), "\r");
            $client['buffer'] = substr($client['buffer'], $end + 1);
            fwrite($client['stream'], 'imap' === $client['kind'] ? $imap($client, $line) : $smtp($client, $line));
        }

        if (isset($client['closed'])) {
            fclose($client['stream']);
            unset($clients[$key]);
        }
    }
    unset($client);
}
