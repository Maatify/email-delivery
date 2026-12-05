<?php

declare(strict_types=1);

namespace Maatify\EmailDelivery\Transport\Internal;

use InvalidArgumentException;

/**
 * @internal The name this client gives itself to the world: the domain of the generated Message-ID and the name in
 * EHLO/HELO (ADR-013). One rule serves an explicit setting and the domain derived from the From address, so both
 * are an ASCII fully qualified domain name in lower case. PHPMailer silently replaces a name it does not accept
 * with `localhost.localdomain`, and falls back to the machine name when none is set; this class never lets either happen.
 */
final class TransportHostname
{
    /** Two or more labels of 1-63 letters, digits and inner hyphens; no trailing dot. `\z`, not `$`, which would accept a final newline. */
    private const FQDN = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    private const MAXIMUM_LENGTH = 253;

    /**
     * @param string $subject what is being validated, for the message: it never contains the rejected value
     *
     * @throws InvalidArgumentException when the name is not an ASCII fully qualified domain name once Unicode is converted
     */
    public static function normalize(string $name, string $subject): string
    {
        if (preg_match('/[^\x00-\x7F]/', $name) === 1) {
            $name = self::toAscii($name, $subject);
        }
        $name = strtolower($name);
        $labels = explode('.', $name);
        if (
            strlen($name) > self::MAXIMUM_LENGTH
            || preg_match(self::FQDN, $name) !== 1
            // A numeric last label is how an IPv4 address looks: never a domain name.
            || ctype_digit($labels[count($labels) - 1])
        ) {
            throw new InvalidArgumentException(
                $subject . ' must be an ASCII fully qualified domain name of at least two labels, for example mail.example.com. '
                . 'A single label, an IP address or literal, a trailing dot, whitespace and other characters are rejected.'
            );
        }

        return $name;
    }

    /**
     * The domain of an address, the part after its last `@`, as a transport name.
     *
     * @throws InvalidArgumentException when the address has no usable domain
     */
    public static function fromAddress(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            throw new InvalidArgumentException('The From address has no domain to name this client by. Set EmailTransportConfigDTO::$hostname.');
        }

        try {
            return self::normalize(substr($address, $at + 1), 'The domain of the From address');
        } catch (InvalidArgumentException $failure) {
            throw new InvalidArgumentException($failure->getMessage() . ' Set EmailTransportConfigDTO::$hostname to name this client explicitly.', 0, $failure);
        }
    }

    private static function toAscii(string $name, string $subject): string
    {
        if (!function_exists('idn_to_ascii')) {
            throw new InvalidArgumentException($subject . ' has non-ASCII characters and ext-intl is not loaded to convert them. Supply the ASCII (punycode) form.');
        }
        // The flags PHPMailer uses for the domain of an address, so both agree on one punycode form.
        $ascii = idn_to_ascii(
            $name,
            IDNA_DEFAULT | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );
        if ($ascii === false) {
            throw new InvalidArgumentException($subject . ' is not a valid internationalized domain name.');
        }

        return $ascii;
    }
}
