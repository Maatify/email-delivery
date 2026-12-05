# Configure SMTP explicitly

[Guides](README.md) · [Transport behavior](../book/transport.md) · [Security policy](../../SECURITY.md)

Supply application-managed SMTP configuration to the readonly `EmailTransportConfigDTO`. The
constructor's required fields are host, port, username, password, fromAddress and fromName. Optional
fields are encryption=null, timeoutSeconds=10, charset='UTF-8', debugLevel=0 and hostname=null.

This reusable factory constructs an adapter; it does not send or connect until the application invokes it.
Arguments come from your secret/configuration system, not literal production credentials in an example.

```php
use Maatify\EmailDelivery\Config\EmailTransportConfigDTO;
use Maatify\EmailDelivery\Transport\SmtpEmailTransport;

function createStartTlsTransport(
    string $host,
    int $port,
    string $username,
    string $password,
    string $fromAddress,
    string $fromName,
): SmtpEmailTransport {
    return new SmtpEmailTransport(new EmailTransportConfigDTO(
        host: $host,
        port: $port,
        username: $username,
        password: $password,
        fromAddress: $fromAddress,
        fromName: $fromName,
        encryption: 'tls',
        debugLevel: 0,
    ));
}
```

Use the provider's STARTTLS port with `tls`, or explicitly choose `ssl` with its SMTPS endpoint/port.
The default null (and values other than these two strings) disable AutoTLS and leave SMTPSecure empty;
the DTO does not enforce an encryption policy. Configure it deliberately rather than assuming a default
prevents plaintext. Keep credentials and debug output restricted; diagnostics can expose message data.
The transport supplies HTML only, with optional Reply-To. SMTP return is not proof of mailbox receipt.

## Name the sending host (Message-ID and EHLO) — 1.4.0 release target

By default PHPMailer names the sending client from `SERVER_NAME` or, in a worker with no web request, from the machine's
own name, and the transport leaves that as it is. **That name appears in the `Message-ID` header of every message and in
`EHLO`**, so an internal host name can reach every recipient. Set the optional `hostname` to name the client yourself,
for example the sender's domain or a sending subdomain (see *Choosing the value* below); nothing changes for a caller that
does not set it:

```php
use Maatify\EmailDelivery\Config\EmailTransportConfigDTO;

$config = new EmailTransportConfigDTO(
    host: $host,
    port: $port,
    username: $username,
    password: $password,
    fromAddress: 'no-reply@example.com',
    fromName: 'Example',
    encryption: 'tls',
    hostname: 'mailer.example.com',
);
```

**Choosing the value.** Some servers refuse a client whose `EHLO`/`HELO` names one of their own hosted domains. When you send
through a provider's SMTP submission server that also hosts the sender's domain, prefer a subdomain you control that is not
hosted there as email, for example `mailer.example.com` as above, over the sender's domain itself. Before relying on a value,
send one test message through your server and check delivery, the `Message-ID` and the `Received` headers of what arrives.
The relay may still record the client's IP address and reverse-DNS name in `Received`; that is outside this library's
control. This is advice, not a guarantee: what a server accepts is its own policy.

The stored value is an ASCII fully qualified domain name of at least two labels, in lower case, without whitespace or a
trailing dot. A name with non-ASCII characters is converted to ASCII (punycode) when `ext-intl` is loaded and the validation
runs on the ASCII result; without `ext-intl` it is rejected, so supply the ASCII form. Anything that is not such a name
throws `InvalidArgumentException` when the DTO is built. The rule decides what the library accepts, not what a relay accepts.
The application supplies the value, for example from its sender address or a configuration key of its own. `send()` adds no validation, but your relay
sees the name in `EHLO` and may refuse the connection or the message because of it (an allow-list of names, a check that the
name resolves), and the name is also an identity a receiver may check by SPF ([RFC 7208 section 2.3](https://www.rfc-editor.org/rfc/rfc7208.html#section-2.3) recommends it). Check
both with your relay and in DNS before you enable it in production; the library does not evaluate or publish SPF, DKIM or DMARC.
See
[host identity](../book/transport.md#host-identity) and [ADR-014](../ADR-014-Transport-Host-Identity.md).
