<?php

declare(strict_types=1);

namespace Maatify\EmailDelivery\Config;

use InvalidArgumentException;
use Maatify\EmailDelivery\Transport\Internal\TransportHostname;

readonly class EmailTransportConfigDTO
{
    /**
     * @param string|null $hostname opt-in: the name this client gives itself, used as the domain of the generated
     *                              Message-ID and as the name in EHLO/HELO. Null (the default) leaves PHPMailer's own
     *                              naming unchanged, which is `SERVER_NAME` or, in a worker, the machine's own name.
     *                              An explicit value must be an ASCII fully qualified domain name of at least two
     *                              labels and is stored in lower case. A name with non-ASCII characters is converted to
     *                              ASCII when ext-intl is loaded, validated as that ASCII result, and rejected without
     *                              ext-intl. No promise is made that a relay accepts the name.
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

    /** The validated, lower-case name set by the constructor's `$hostname`, or null to leave PHPMailer's own naming. */
    public ?string $hostname;
}
