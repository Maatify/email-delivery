<?php

declare(strict_types=1);

/**
 * Test-only child process: a minimal one-connection SMTP server that records what its client sends. It listens on
 * an ephemeral loopback port, publishes the port, serves exactly one client session (AUTH LOGIN, one message) and
 * writes what it saw. It plays no real server's role and keeps no credentials: the AUTH exchange is answered and
 * its secrets are never stored.
 *
 * Usage: php smtp-capture-sink.php <directory> [reject-ehlo]
 *   <directory>   receives `port` once the socket listens, then `capture.json` once the session ended
 *   reject-ehlo   answers EHLO with 502, so the client falls back to HELO
 */

use Tests\Support\ChildProcessFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$directory = (string) ($argv[1] ?? '');
$rejectEhlo = ($argv[2] ?? '') === 'reject-ehlo';

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "The sink could not listen: $errorMessage ($errorCode)\n");
    exit(2);
}
$name = stream_socket_get_name($server, false);
if ($name === false) {
    fwrite(STDERR, "The sink has no local address.\n");
    exit(2);
}
// The barrier: the parent connects only after this file exists, so the socket is already listening.
ChildProcessFile::write($directory . '/port', substr($name, (int) strrpos($name, ':') + 1));

// A hang guard only: nothing in the session depends on how long it takes.
$client = stream_socket_accept($server, 30);
if ($client === false) {
    fwrite(STDERR, "No client connected.\n");
    exit(3);
}
stream_set_timeout($client, 30);

$send = static function (string $reply) use ($client): void {
    fwrite($client, $reply . "\r\n");
};
$capture = ['greeting' => null, 'greetingVerb' => null, 'mailFrom' => null, 'rcptTo' => [], 'data' => null, 'ehloRejected' => false];

$send('220 sink.example.test ESMTP ready');
while (($line = fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    $verb = strtoupper(strtok($line, ' ') ?: '');
    $argument = trim((string) substr($line, strlen($verb)));
    switch ($verb) {
        case 'EHLO':
            $capture['greetingVerb'] ??= 'EHLO';
            $capture['greeting'] ??= $argument;
            if ($rejectEhlo) {
                $capture['ehloRejected'] = true;
                $send('502 5.5.1 EHLO is not supported here');
                break;
            }
            $send('250-sink.example.test');
            $send('250-AUTH LOGIN PLAIN');
            $send('250 8BITMIME');
            break;
        case 'HELO':
            $capture['greetingVerb'] = 'HELO';
            $capture['greeting'] = $argument;
            $send('250 sink.example.test');
            break;
        case 'AUTH':
            // AUTH LOGIN: username and password are base64 lines. Neither is stored.
            $send('334 VXNlcm5hbWU6');
            fgets($client);
            $send('334 UGFzc3dvcmQ6');
            fgets($client);
            $send('235 2.7.0 Authentication succeeded');
            break;
        case 'MAIL':
            $capture['mailFrom'] = $argument;
            $send('250 2.1.0 Sender accepted');
            break;
        case 'RCPT':
            $capture['rcptTo'][] = $argument;
            $send('250 2.1.5 Recipient accepted');
            break;
        case 'DATA':
            $send('354 End data with <CR><LF>.<CR><LF>');
            $data = '';
            while (($row = fgets($client)) !== false) {
                if ($row === ".\r\n") {
                    break;
                }
                // Undo SMTP dot-stuffing.
                $data .= str_starts_with($row, '..') ? substr($row, 1) : $row;
            }
            $capture['data'] = $data;
            $send('250 2.0.0 Message accepted');
            break;
        case 'QUIT':
            $send('221 2.0.0 Bye');
            break 2;
        default:
            $send('250 2.0.0 OK');
    }
}

ChildProcessFile::write($directory . '/capture.json', json_encode($capture, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
