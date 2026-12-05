<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Maatify\EmailDelivery\Config\EmailTransportConfigDTO;
use Maatify\EmailDelivery\DTO\RenderedEmailDTO;
use Maatify\EmailDelivery\Exception\EmailTransportException;
use Maatify\EmailDelivery\Transport\SmtpEmailTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SmtpCaptureSink;

/**
 * What the transport tells the world about its own host (issue #26, ADR-013): the Message-ID domain every recipient
 * sees and the name given in EHLO/HELO. The real transport sends to an in-test SMTP server, so every assertion is on
 * bytes that crossed a socket. Without a web request there is no SERVER_NAME, and PHPMailer falls back to the
 * machine's own name; with one it uses SERVER_NAME. Neither may reach the wire.
 */
final class SmtpEmailTransportIdentityTest extends TestCase
{
    private ?SmtpCaptureSink $sink = null;

    /** @var array{set: bool, value: mixed} */
    private array $serverName;

    protected function setUp(): void
    {
        $this->serverName = ['set' => array_key_exists('SERVER_NAME', $_SERVER), 'value' => $_SERVER['SERVER_NAME'] ?? null];
        unset($_SERVER['SERVER_NAME']);
    }

    protected function tearDown(): void
    {
        $this->sink?->close();
        $this->sink = null;
        if ($this->serverName['set']) {
            $_SERVER['SERVER_NAME'] = $this->serverName['value'];
        } else {
            unset($_SERVER['SERVER_NAME']);
        }
    }

    public function testTheMessageIdAndTheGreetingUseTheSenderDomainNotTheMachineName(): void
    {
        $sent = $this->send('sender@example.com');

        self::assertMatchesRegularExpression('/^<[A-Za-z0-9]{20,}@example\.com>$/', $sent['messageId']);
        self::assertSame('EHLO', $sent['verb']);
        self::assertSame('example.com', $sent['greeting']);
        $machine = gethostname();
        self::assertIsString($machine);
        self::assertNotSame(strtolower($machine), $sent['messageIdDomain']);
        self::assertNotSame(strtolower($machine), $sent['greeting']);
    }

    public function testAWebServerNameDoesNotReachTheMessageIdOrTheGreeting(): void
    {
        $_SERVER['SERVER_NAME'] = 'internal-web-01.example.invalid';

        $sent = $this->send('sender@example.com');

        self::assertSame('example.com', $sent['messageIdDomain']);
        self::assertSame('example.com', $sent['greeting']);
        self::assertStringNotContainsString('internal-web-01', $sent['messageId']);
    }

    public function testAnUpperCaseSenderDomainIsLowerCased(): void
    {
        $sent = $this->send('Sender@Example.COM');

        self::assertSame('example.com', $sent['messageIdDomain']);
        self::assertSame('example.com', $sent['greeting']);
    }

    public function testTheLastAtSignDecidesTheSenderDomain(): void
    {
        $sent = $this->send('"quoted@local"@example.com');

        self::assertSame('example.com', $sent['messageIdDomain']);
        self::assertSame('example.com', $sent['greeting']);
    }

    public function testAnInternationalizedSenderDomainIsUsedInItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            self::markTestSkipped('ext-intl converts the internationalized domain; the rejection without it has its own test.');
        }

        $sent = $this->send('sender@bücher.example');

        self::assertSame('xn--bcher-kva.example', $sent['messageIdDomain']);
        self::assertSame('xn--bcher-kva.example', $sent['greeting']);
        // The From header carries the same punycode form: one name for the sender everywhere.
        self::assertSame('Fixture Sender <sender@xn--bcher-kva.example>', $this->sink()->header('From'));
    }

    public function testAnExplicitHostnameNamesBothTheMessageIdAndTheGreeting(): void
    {
        $sent = $this->send('sender@example.com', 'Mail.Example.NET');

        self::assertSame('mail.example.net', $sent['messageIdDomain']);
        self::assertSame('mail.example.net', $sent['greeting']);
        self::assertSame('FROM:<sender@example.com>', $sent['mailFrom'], 'The envelope sender stays the From address.');
    }

    public function testAnExplicitHostnameWinsOverAServerNameToo(): void
    {
        $_SERVER['SERVER_NAME'] = 'internal-web-01.example.invalid';

        $sent = $this->send('sender@example.com', 'mail.example.net');

        self::assertSame('mail.example.net', $sent['messageIdDomain']);
        self::assertSame('mail.example.net', $sent['greeting']);
    }

    public function testTheHeloFallbackCarriesTheSameName(): void
    {
        $sent = $this->send('sender@example.com', null, rejectEhlo: true);

        self::assertTrue($this->sink()->capture()['ehloRejected']);
        self::assertSame('HELO', $sent['verb']);
        self::assertSame('example.com', $sent['greeting']);
        self::assertSame('example.com', $sent['messageIdDomain']);
    }

    /** @return iterable<string, array{string}> */
    public static function addressLiteralSenders(): iterable
    {
        yield 'IPv4 literal' => ['sender@[192.0.2.1]'];
        yield 'IPv6 literal' => ['sender@[IPv6:2001:db8::1]'];
    }

    #[DataProvider('addressLiteralSenders')]
    public function testASenderDomainThatIsNotANameFailsBeforeAnyConnectionAndNeverFallsBackToTheMachineName(string $from): void
    {
        $sink = $this->sink();
        $config = new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', $from, 'Fixture Sender', null, 10);

        try {
            (new SmtpEmailTransport($config))->send('recipient@example.net', new RenderedEmailDTO('Fixture', '<p>Fixture body.</p>', 'welcome', 'en'));
            self::fail('A sender domain that is not a fully qualified domain name was accepted.');
        } catch (EmailTransportException $failure) {
            self::assertStringStartsWith('Email Transport Error: ', $failure->getMessage());
            self::assertStringContainsString('EmailTransportConfigDTO::$hostname', $failure->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $failure->getPrevious());
        }

        // Clients are served in connection order: the probe is first only if the failed send never connected.
        $sink->connectAsProbe();
        self::assertSame(SmtpCaptureSink::PROBE_NAME, $sink->capture()['greeting']);
    }

    #[DataProvider('addressLiteralSenders')]
    public function testAnExplicitHostnameRescuesASenderDomainThatIsNotAName(string $from): void
    {
        $sent = $this->send($from, 'mail.example.net');

        self::assertSame('mail.example.net', $sent['messageIdDomain']);
        self::assertSame('mail.example.net', $sent['greeting']);
    }

    public function testAnInvalidSenderAddressStillFailsInPhpMailerAsBefore(): void
    {
        $sink = $this->sink();
        $config = new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', 'not-an-address', 'Fixture Sender', null, 10);

        try {
            (new SmtpEmailTransport($config))->send('recipient@example.net', new RenderedEmailDTO('Fixture', '<p>Fixture body.</p>', 'welcome', 'en'));
            self::fail('An invalid sender address was accepted.');
        } catch (EmailTransportException $failure) {
            // The failure comes from PHPMailer's own address check, before any hostname is derived: unchanged.
            self::assertStringStartsWith('PHPMailer Error: ', $failure->getMessage());
        }
    }

    private function sink(bool $rejectEhlo = false): SmtpCaptureSink
    {
        return $this->sink ??= SmtpCaptureSink::start($rejectEhlo);
    }

    /**
     * Sends one message through the real transport to the sink and reads back what crossed the socket.
     *
     * @return array{messageId: string, messageIdDomain: string, verb: ?string, greeting: ?string, mailFrom: ?string}
     */
    private function send(string $from, ?string $hostname = null, bool $rejectEhlo = false): array
    {
        $sink = $this->sink($rejectEhlo);
        $config = new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', $from, 'Fixture Sender', null, 10, hostname: $hostname);

        (new SmtpEmailTransport($config))->send('recipient@example.net', new RenderedEmailDTO('Fixture', '<p>Fixture body.</p>', 'welcome', 'en'));

        $messageId = $sink->header('Message-ID');
        self::assertNotNull($messageId, 'The sink received a Message-ID header.');
        if (preg_match('/^<[^@<>]+@([^@<>]+)>$/', $messageId, $match) !== 1) {
            self::fail('The Message-ID is not <local@domain>.');
        }
        $capture = $sink->capture();

        return [
            'messageId' => $messageId,
            'messageIdDomain' => $match[1],
            'verb' => $capture['greetingVerb'],
            'greeting' => $capture['greeting'],
            'mailFrom' => $capture['mailFrom'],
        ];
    }
}
