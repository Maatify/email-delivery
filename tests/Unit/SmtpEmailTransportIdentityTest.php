<?php

declare(strict_types=1);

namespace Tests\Unit;

use Maatify\EmailDelivery\Config\EmailTransportConfigDTO;
use Maatify\EmailDelivery\DTO\RenderedEmailDTO;
use Maatify\EmailDelivery\Exception\EmailTransportException;
use Maatify\EmailDelivery\Transport\SmtpEmailTransport;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Tests\Support\SmtpCaptureSink;

/**
 * What the transport tells the world about its own host (issue #26, ADR-014): the Message-ID domain every recipient
 * sees and the name given in EHLO/HELO. The real transport sends to an in-test SMTP server, so every assertion is on
 * bytes that crossed a socket.
 *
 * By default nothing changes: PHPMailer names the client from SERVER_NAME or, in a worker with no web request, from
 * the machine's own name. That is how the machine name reaches every recipient, and it is the owner's decision to keep
 * it as the default. The optional `hostname` setting is the way to stop it.
 */
final class SmtpEmailTransportIdentityTest extends TestCase
{
    /**
     * Sender domains used where the test must tell "PHPMailer picked the name" from "the name was taken from the sender".
     * The name PHPMailer picks is the machine's own, which a test cannot choose, so a fixture domain is taken from this list
     * only after checking that it differs from that name (see senderDomainOtherThan()).
     */
    private const SENDER_DOMAINS = ['example.com', 'example.net', 'example.org'];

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

    // --- The default: the identity choice is unchanged. It is whatever PHPMailer resolves on its own.

    public function testByDefaultTheMessageIdAndTheGreetingStillFollowPhpMailersOwnNaming(): void
    {
        $ownName = self::phpMailersOwnName();
        $machine = gethostname();
        self::assertIsString($machine);
        // Pins the premise: with no web request PHPMailer picks the machine's own name (or its fallback for an invalid one).
        self::assertSame(PHPMailer::isValidHost($machine) ? $machine : 'localhost.localdomain', $ownName);

        // A sender domain that is certainly not PHPMailer's own name, so that taking the name from the sender would show.
        $senderDomain = self::senderDomainOtherThan($ownName);
        $sent = $this->send('sender@' . $senderDomain);

        self::assertSame($ownName, $sent['messageIdDomain']);
        self::assertSame('EHLO', $sent['verb']);
        self::assertSame($ownName, $sent['greeting']);
        self::assertNotSame($senderDomain, $sent['messageIdDomain'], 'The From domain is not used unless a hostname is set.');
    }

    public function testByDefaultAServerNameStillNamesTheClient(): void
    {
        $_SERVER['SERVER_NAME'] = 'internal-web-01.example.invalid';

        $sent = $this->send('sender@example.com');

        self::assertSame('internal-web-01.example.invalid', $sent['messageIdDomain']);
        self::assertSame('internal-web-01.example.invalid', $sent['greeting']);
        self::assertSame(self::phpMailersOwnName(), $sent['messageIdDomain']);
    }

    public function testByDefaultTheHeloFallbackStillCarriesPhpMailersName(): void
    {
        $sent = $this->send('sender@' . self::senderDomainOtherThan(self::phpMailersOwnName()), null, rejectEhlo: true);

        self::assertTrue($this->sink()->capture()['ehloRejected']);
        self::assertSame('HELO', $sent['verb']);
        self::assertSame(self::phpMailersOwnName(), $sent['greeting']);
        self::assertSame(self::phpMailersOwnName(), $sent['messageIdDomain']);
    }

    // Regression controls for the environment: the assertions above must not depend on what the machine is called.

    public function testByDefaultASenderDomainThatEqualsPhpMailersNameDoesNotDisturbTheChoice(): void
    {
        // The machine's own name cannot be set from a test, but PHPMailer takes SERVER_NAME before it, so this is the same
        // coincidence: the name PHPMailer picks is also the sender's domain. Correct code passes here on any machine.
        $_SERVER['SERVER_NAME'] = 'example.com';
        self::assertSame('example.com', self::phpMailersOwnName());

        $sent = $this->send('sender@example.com');

        self::assertSame('example.com', $sent['messageIdDomain']);
        self::assertSame('example.com', $sent['greeting']);
    }

    public function testTheFixtureSenderDomainIsNeverThePhpMailerName(): void
    {
        foreach (self::SENDER_DOMAINS as $name) {
            self::assertNotSame($name, self::senderDomainOtherThan($name), 'A fixture sender domain equal to the name PHPMailer picks.');
        }
        self::assertNotSame('example.com', self::senderDomainOtherThan('Example.COM'), 'The comparison ignores case.');
    }

    public function testByDefaultASenderAddressLiteralStillSendsAsBefore(): void
    {
        $sent = $this->send('sender@[192.0.2.1]');

        self::assertSame(self::phpMailersOwnName(), $sent['messageIdDomain']);
        self::assertSame('FROM:<sender@[192.0.2.1]>', $sent['mailFrom']);
    }

    public function testAnInvalidSenderAddressStillFailsInPhpMailerAsBefore(): void
    {
        $sink = $this->sink();
        $config = new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', 'not-an-address', 'Fixture Sender', null, 10);

        try {
            (new SmtpEmailTransport($config))->send('recipient@example.net', new RenderedEmailDTO('Fixture', '<p>Fixture body.</p>', 'welcome', 'en'));
            self::fail('An invalid sender address was accepted.');
        } catch (EmailTransportException $failure) {
            self::assertStringStartsWith('PHPMailer Error: ', $failure->getMessage());
        }
    }

    // --- The setting: an explicit hostname names the client in both places, and the machine's name is gone.

    public function testAnExplicitHostnameNamesBothTheMessageIdAndTheGreeting(): void
    {
        $sent = $this->send('sender@example.com', 'Mail.Example.NET');

        self::assertMatchesRegularExpression('/^<[A-Za-z0-9]{20,}@mail\.example\.net>$/', $sent['messageId']);
        self::assertSame('EHLO', $sent['verb']);
        self::assertSame('mail.example.net', $sent['greeting']);
        self::assertSame('FROM:<sender@example.com>', $sent['mailFrom'], 'The envelope sender stays the From address.');
        // The exact configured name above is what proves the machine's own name is not sent; a comparison with the machine's
        // name would fail on a machine that happens to carry that name, where nothing leaks.
    }

    public function testAnExplicitHostnameWinsOverAServerNameToo(): void
    {
        $_SERVER['SERVER_NAME'] = 'internal-web-01.example.invalid';

        $sent = $this->send('sender@example.com', 'mail.example.net');

        self::assertSame('mail.example.net', $sent['messageIdDomain']);
        self::assertSame('mail.example.net', $sent['greeting']);
    }

    public function testAnExplicitHostnameNamesTheHeloFallbackToo(): void
    {
        $sent = $this->send('sender@example.com', 'mail.example.net', rejectEhlo: true);

        self::assertTrue($this->sink()->capture()['ehloRejected']);
        self::assertSame('HELO', $sent['verb']);
        self::assertSame('mail.example.net', $sent['greeting']);
        self::assertSame('mail.example.net', $sent['messageIdDomain']);
    }

    public function testTheHostnameNeedNotBeTheSenderDomain(): void
    {
        $sent = $this->send('sender@example.com', 'example.org');

        self::assertSame('example.org', $sent['messageIdDomain']);
        self::assertSame('example.org', $sent['greeting']);
        self::assertSame('Fixture Sender <sender@example.com>', $this->sink()->header('From'));
    }

    public function testAnInternationalizedHostnameIsUsedInItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            self::markTestSkipped('ext-intl converts the name; the rejection without it has its own test.');
        }

        $sent = $this->send('sender@example.com', 'bücher.example');

        self::assertSame('xn--bcher-kva.example', $sent['messageIdDomain']);
        self::assertSame('xn--bcher-kva.example', $sent['greeting']);
    }

    /** A fixture sender domain that is not the given name, compared without regard to case. */
    private static function senderDomainOtherThan(string $name): string
    {
        foreach (self::SENDER_DOMAINS as $domain) {
            if (strtolower($name) !== $domain) {
                return $domain;
            }
        }
        self::fail('No fixture sender domain differs from the given name.');
    }

    /** What PHPMailer itself resolves in this process, the value the transport must leave in place by default. */
    private static function phpMailersOwnName(): string
    {
        return (new class () extends PHPMailer {
            public function ownName(): string
            {
                return $this->serverHostname();
            }
        })->ownName();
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
        // Without a hostname the DTO is built exactly as before this setting existed, so these default-path tests also run on
        // the release that has no `hostname` argument and prove that nothing changed there.
        $config = $hostname === null
            ? new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', $from, 'Fixture Sender', null, 10)
            : new EmailTransportConfigDTO('127.0.0.1', $sink->port(), 'fixture-user', 'fixture-password', $from, 'Fixture Sender', null, 10, hostname: $hostname);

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
