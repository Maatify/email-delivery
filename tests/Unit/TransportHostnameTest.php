<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Maatify\EmailDelivery\Transport\Internal\TransportHostname;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The one rule for the name this client gives itself (ADR-013): an ASCII fully qualified domain name, lower case. */
final class TransportHostnameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function acceptedNames(): iterable
    {
        yield 'plain' => ['example.com', 'example.com'];
        yield 'upper case is lowered' => ['Mail.Example.COM', 'mail.example.com'];
        yield 'two one-letter labels' => ['a.b', 'a.b'];
        yield 'inner hyphen' => ['a-b.example.com', 'a-b.example.com'];
        yield 'digit-led label' => ['1.example.com', '1.example.com'];
        yield 'punycode label' => ['xn--bcher-kva.example', 'xn--bcher-kva.example'];
        yield 'label of 63 characters' => [str_repeat('a', 63) . '.example.com', str_repeat('a', 63) . '.example.com'];
        yield 'name of 253 characters' => [self::nameWithLastLabel(61), self::nameWithLastLabel(61)];
    }

    #[DataProvider('acceptedNames')]
    public function testAValidNameIsAcceptedAndNormalized(string $name, string $expected): void
    {
        self::assertSame($expected, TransportHostname::normalize($name, 'The name'));
        // Stricter than PHPMailer's own check, so PHPMailer never swaps it for localhost.localdomain.
        self::assertTrue(PHPMailer::isValidHost($expected));
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'single label' => ['example'];
        yield 'localhost' => ['localhost'];
        yield 'trailing dot' => ['example.com.'];
        yield 'leading dot' => ['.example.com'];
        yield 'empty label' => ['a..example.com'];
        yield 'leading space' => [' example.com'];
        yield 'trailing space' => ['example.com '];
        yield 'inner space' => ['exa mple.com'];
        yield 'trailing newline' => ["example.com\n"];
        yield 'header injection' => ["example.com\r\nBcc: victim@example.net"];
        yield 'NUL byte' => ["example.com\0"];
        yield 'an address' => ['user@example.com'];
        yield 'IPv4 address' => ['192.0.2.1'];
        yield 'numeric last label' => ['example.123'];
        yield 'IPv4 literal' => ['[192.0.2.1]'];
        yield 'IPv6 literal' => ['[IPv6:2001:db8::1]'];
        yield 'IPv6 address' => ['2001:db8::1'];
        yield 'leading hyphen' => ['-a.example.com'];
        yield 'trailing hyphen' => ['a-.example.com'];
        yield 'underscore' => ['a_b.example.com'];
        yield 'wildcard' => ['*.example.com'];
        yield 'label of 64 characters' => [str_repeat('a', 64) . '.example.com'];
        yield 'name of 254 characters' => [self::nameWithLastLabel(62)];
        yield 'no-break space' => ["\u{00A0}example.com"];
    }

    #[DataProvider('rejectedNames')]
    public function testAnInvalidNameIsRejected(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        TransportHostname::normalize($name, 'The name');
    }

    public function testTheMessageNamesTheSubjectAndNeverTheRejectedValue(): void
    {
        try {
            TransportHostname::normalize('confidential-internal-host', 'The setting');
            self::fail('A single label was accepted.');
        } catch (InvalidArgumentException $failure) {
            self::assertStringStartsWith('The setting must be an ASCII fully qualified domain name', $failure->getMessage());
            self::assertStringNotContainsString('confidential-internal-host', $failure->getMessage());
        }
    }

    public function testAnInternationalizedNameIsConvertedToItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            self::markTestSkipped('ext-intl converts the name; the rejection without it has its own test.');
        }

        self::assertSame('xn--bcher-kva.example', TransportHostname::normalize('bücher.example', 'The name'));
        self::assertSame('xn--bcher-kva.example', TransportHostname::normalize('BÜCHER.Example', 'The name'));
        self::assertSame('xn--bcher-kva.example', TransportHostname::normalize('bu' . "\u{0308}" . 'cher.example', 'The name'), 'A decomposed form converts to the same name.');
    }

    public function testAnInternationalizedNameThatCannotBeConvertedIsRejected(): void
    {
        if (!function_exists('idn_to_ascii')) {
            self::markTestSkipped('Needs ext-intl to reach the conversion.');
        }
        $this->expectException(InvalidArgumentException::class);

        // A label of 64 characters once converted is not a valid domain name label.
        TransportHostname::normalize(str_repeat('ü', 60) . '.example', 'The name');
    }

    public function testWithoutExtIntlAnInternationalizedNameIsRejectedAndAnAsciiNameIsNot(): void
    {
        // A child with idn_to_ascii disabled, so this runs the no-extension branch whether or not ext-intl is loaded here.
        $code = <<<'PHP'
            require $argv[1];
            echo function_exists('idn_to_ascii') ? 'present' : 'absent', "\n";
            echo Maatify\EmailDelivery\Transport\Internal\TransportHostname::normalize('Example.COM', 'The name'), "\n";
            try {
                Maatify\EmailDelivery\Transport\Internal\TransportHostname::normalize('bücher.example', 'The name');
                echo "accepted\n";
            } catch (InvalidArgumentException $failure) {
                echo $failure->getMessage(), "\n";
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=idn_to_ascii', '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame('', $errors);
        self::assertIsString($output);
        $lines = explode("\n", trim($output));
        self::assertSame('absent', $lines[0], 'The child really has no idn_to_ascii.');
        self::assertSame('example.com', $lines[1]);
        self::assertStringContainsString('ext-intl is not loaded', $lines[2] ?? '');
    }

    /** @return iterable<string, array{string, string}> */
    public static function addressDomains(): iterable
    {
        yield 'plain' => ['sender@example.com', 'example.com'];
        yield 'upper case' => ['Sender@EXAMPLE.com', 'example.com'];
        yield 'last at-sign decides' => ['"quoted@local"@example.com', 'example.com'];
        yield 'subdomain' => ['no-reply@mail.example.org', 'mail.example.org'];
    }

    #[DataProvider('addressDomains')]
    public function testTheDomainOfAnAddressIsTheNameAfterItsLastAtSign(string $address, string $expected): void
    {
        self::assertSame($expected, TransportHostname::fromAddress($address));
    }

    /** @return iterable<string, array{string}> */
    public static function addressesWithoutAUsableDomain(): iterable
    {
        yield 'no at-sign' => ['sender'];
        yield 'no at-sign, dotted like a domain' => ['sender.example.com'];
        yield 'empty domain' => ['sender@'];
        yield 'single-label domain' => ['sender@localhost'];
        yield 'trailing dot' => ['sender@example.com.'];
        yield 'IPv4 literal' => ['sender@[192.0.2.1]'];
        yield 'IPv6 literal' => ['sender@[IPv6:2001:db8::1]'];
    }

    #[DataProvider('addressesWithoutAUsableDomain')]
    public function testAnAddressWithoutAUsableDomainIsRejectedWithAPointerToTheSetting(string $address): void
    {
        try {
            TransportHostname::fromAddress($address);
            self::fail('An address without a usable domain was accepted.');
        } catch (InvalidArgumentException $failure) {
            self::assertStringContainsString('EmailTransportConfigDTO::$hostname', $failure->getMessage());
        }
    }

    /** Three labels of 63 characters and a last one of the given length: 253 characters in all with 61, 254 with 62. */
    private static function nameWithLastLabel(int $lastLabelLength): string
    {
        return implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', $lastLabelLength)]);
    }
}
