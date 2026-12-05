<?php

declare(strict_types=1);

namespace Maatify\EmailDelivery\Config;

use InvalidArgumentException;
use Maatify\EmailDelivery\Transport\Internal\TransportHostname;

readonly class EmailTransportConfigDTO
{
    /**
     * @param string|null $hostname the name this client gives itself: the domain of the generated Message-ID and
     *                              the name in EHLO/HELO. Null (the default) uses the domain of `$fromAddress`,
     *                              never the machine name. An explicit value must be an ASCII fully qualified
     *                              domain name of at least two labels (Unicode is converted when ext-intl is loaded)
     *                              and is stored in lower case.
     *
     * @throws InvalidArgumentException when `$hostname` is not a fully qualified domain name
     */
    public function __construct(
        public string $host,
        public int $port,
        public string $username,
        public string $password,
        public string $fromAddress,
        public string $fromName,
        public ?string $encryption = null,
        public int $timeoutSeconds = 10,
        public string $charset = 'UTF-8',
        public int $debugLevel = 0,
        ?string $hostname = null,
    ) {
        $this->hostname = $hostname === null
            ? null
            : TransportHostname::normalize($hostname, 'EmailTransportConfigDTO::$hostname');
    }

    /** The validated, lower-case name set by the constructor's `$hostname`, or null to derive it from `$fromAddress`. */
    public ?string $hostname;
}
