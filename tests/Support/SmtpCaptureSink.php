<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Test-only: starts tests/Support/smtp-capture-sink.php, a one-connection SMTP server in a child process, and reads
 * back what its one client sent. It needs a child process because PHPMailer blocks on the server's replies. The
 * waits below are hang guards only: the child publishes its port and its result as atomic files, so nothing is
 * read before it is complete and no assertion depends on how long anything took.
 */
final class SmtpCaptureSink
{
    public const PROBE_NAME = 'probe.example.test';

    private const HANG_GUARD_SECONDS = 30;

    /** @var resource */
    private $process;

    private string $directory;

    private function __construct()
    {
    }

    public static function start(bool $rejectEhlo = false): self
    {
        $sink = new self();
        $directory = sys_get_temp_dir() . '/email-delivery-sink-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('The sink directory was not created.');
        }
        $sink->directory = $directory;
        $command = [PHP_BINARY, __DIR__ . '/smtp-capture-sink.php', $directory];
        if ($rejectEhlo) {
            $command[] = 'reject-ehlo';
        }
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $directory . '/stdout', 'w'], 2 => ['file', $directory . '/stderr', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The sink process was not started.');
        }
        $sink->process = $process;

        return $sink;
    }

    /** The loopback port the sink listens on. It is known once the sink wrote it, which happens after it listens. */
    public function port(): int
    {
        return (int) $this->waitFor('port');
    }

    /**
     * What the one client session sent. The sink writes this when the session ended.
     *
     * @return array{greeting: ?string, greetingVerb: ?string, mailFrom: ?string, rcptTo: list<string>, data: ?string, ehloRejected: bool}
     */
    public function capture(): array
    {
        $decoded = json_decode($this->waitFor('capture.json'), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('The sink capture is not an object.');
        }
        /** @var array{greeting: ?string, greetingVerb: ?string, mailFrom: ?string, rcptTo: list<string>, data: ?string, ehloRejected: bool} $decoded */
        return $decoded;
    }

    /**
     * Connects as a client of its own and ends the session. The sink serves clients in the order they connected,
     * so afterwards `capture()['greeting']` is {@see self::PROBE_NAME} exactly when no one connected before the
     * probe. This is how a test proves that a failing send never opened a connection, without waiting for anything.
     */
    public function connectAsProbe(): void
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port(), $errorCode, $errorMessage, self::HANG_GUARD_SECONDS);
        if ($socket === false) {
            throw new RuntimeException("The probe could not connect: $errorMessage ($errorCode)");
        }
        stream_set_timeout($socket, self::HANG_GUARD_SECONDS);
        fwrite($socket, 'EHLO ' . self::PROBE_NAME . "\r\nQUIT\r\n");
        // Read until the sink closes the connection, which it does once the session ended and the capture is written.
        stream_get_contents($socket);
        fclose($socket);
    }

    /** The value of one header of the captured message, or null. Only the first occurrence is read. */
    public function header(string $name): ?string
    {
        $data = $this->capture()['data'];
        if ($data === null) {
            return null;
        }
        $head = explode("\r\n\r\n", $data, 2)[0];
        // Unfold continuation lines before matching.
        $head = (string) preg_replace('/\r\n[ \t]+/', ' ', $head);
        if (preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.*)$/mi', $head, $match) !== 1) {
            return null;
        }

        return rtrim($match[1], "\r");
    }

    public function close(): void
    {
        $status = proc_get_status($this->process);
        if ($status['running']) {
            // The test ended before the session did (an assertion failed, or the client never connected).
            proc_terminate($this->process);
        }
        proc_close($this->process);
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    private function waitFor(string $file): string
    {
        $path = $this->directory . '/' . $file;
        $deadline = microtime(true) + self::HANG_GUARD_SECONDS;
        do {
            clearstatcache(true, $path);
            if (is_file($path)) {
                $content = file_get_contents($path);
                if ($content === false) {
                    throw new RuntimeException("The sink file $file was not readable.");
                }

                return $content;
            }
            $status = proc_get_status($this->process);
            if (!$status['running'] && !is_file($path)) {
                $error = @file_get_contents($this->directory . '/stderr');
                throw new RuntimeException("The sink ended without writing $file. Its stderr: " . ($error === false ? '' : trim($error)));
            }
            usleep(2_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("The sink did not write $file before the hang guard.");
    }
}
