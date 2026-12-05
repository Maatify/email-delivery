<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Maatify\EmailDelivery\Config\EmailTransportConfigDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmailTransportConfigDTOTest extends TestCase
{
    public function testConstructorAssignmentAndDefaults(): void
    {
        $dto = new EmailTransportConfigDTO(
            host: 'smtp.example.com',
            port: 587,
            username: 'user@example.com',
            password: 'secret_password',
            fromAddress: 'no-reply@example.com',
            fromName: 'System'
        );

        $this->assertSame('smtp.example.com', $dto->host);
        $this->assertSame(587, $dto->port);
        $this->assertSame('user@example.com', $dto->username);
        $this->assertSame('secret_password', $dto->password);
        $this->assertSame('no-reply@example.com', $dto->fromAddress);
        $this->assertSame('System', $dto->fromName);

        // Check defaults
        $this->assertNull($dto->encryption);
        $this->assertSame(10, $dto->timeoutSeconds);
        $this->assertSame('UTF-8', $dto->charset);
        $this->assertSame(0, $dto->debugLevel);
        $this->assertNull($dto->hostname, 'No hostname by default: the transport leaves PHPMailer\'s own naming in place.');
    }

    public function testTheTenArgumentsOfEarlierReleasesStillBindPositionally(): void
    {
        $dto = new EmailTransportConfigDTO('smtp.example.com', 587, 'user', 'pwd', 'from@example.com', 'Name', 'tls', 5, 'UTF-8', 1);

        $this->assertSame('tls', $dto->encryption);
        $this->assertSame(5, $dto->timeoutSeconds);
        $this->assertSame(1, $dto->debugLevel);
        $this->assertNull($dto->hostname);
    }

    public function testAnExplicitHostnameIsStoredLowerCased(): void
    {
        $dto = new EmailTransportConfigDTO('smtp.example.com', 587, 'user', 'pwd', 'from@example.com', 'Name', hostname: 'Mail.Example.NET');

        $this->assertSame('mail.example.net', $dto->hostname);
    }

    /** @return iterable<string, array{string}> */
    public static function hostnamesThatAreNotFullyQualifiedAsciiDomainNames(): iterable
    {
        yield 'empty' => [''];
        yield 'single label' => ['localhost'];
        yield 'trailing dot' => ['mail.example.net.'];
        yield 'surrounding whitespace is not trimmed' => [' mail.example.net'];
        yield 'trailing newline' => ["mail.example.net\n"];
        yield 'IP address' => ['192.0.2.1'];
        yield 'IP literal' => ['[192.0.2.1]'];
        yield 'address' => ['user@mail.example.net'];
    }

    #[DataProvider('hostnamesThatAreNotFullyQualifiedAsciiDomainNames')]
    public function testAnInvalidHostnameFailsAtConstruction(string $hostname): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EmailTransportConfigDTO::$hostname must be an ASCII fully qualified domain name');

        new EmailTransportConfigDTO('smtp.example.com', 587, 'user', 'pwd', 'from@example.com', 'Name', hostname: $hostname);
    }

    public function testOverrideDefaults(): void
    {
        $dto = new EmailTransportConfigDTO(
            host: 'smtp.example.com',
            port: 465,
            username: 'user',
            password: 'pwd',
            fromAddress: 'from@domain',
            fromName: 'Name',
            encryption: 'ssl',
            timeoutSeconds: 30,
            charset: 'ISO-8859-1',
            debugLevel: 2
        );

        $this->assertSame('ssl', $dto->encryption);
        $this->assertSame(30, $dto->timeoutSeconds);
        $this->assertSame('ISO-8859-1', $dto->charset);
        $this->assertSame(2, $dto->debugLevel);
    }
}
