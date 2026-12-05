# SMTP transport

[Book](README.md) · [Configure SMTP](../how-to/configure-smtp.md) · [Security architecture](../../SECURITY_AUDIT.md)

`SmtpEmailTransport(EmailTransportConfigDTO $config)` implements `EmailTransportInterface`.
`send(string $recipientEmail, RenderedEmailDTO $email, ?string $replyToEmail=null): void` is the
network boundary. It creates PHPMailer in exception mode, configures SMTP authentication, sets
From/recipient, optional Reply-To, literal subject and HTML body, then calls `send()`. The published
1.2.0 dependency accepts PHPMailer 6.9; the published 1.3.0 release adds PHPMailer 7 support.
See the [1.3.0 publication record](../releases/1.3.0-publication.md) and [PHPMailer 6.9 and 7](#phpmailer-69-and-7).
The published 1.4.0 release requires PHPMailer `^7.4.1`: see the [1.4.0 publication record](../releases/1.4.0-publication.md)
and [PHPMailer 7.4.1 or later](#phpmailer-741-or-later). It also
lets you name the sending client with an optional `hostname`, which neither 1.2.0 nor 1.3.0 has: see
[Host identity](#host-identity).

| Configuration | Actual behavior |
| --- | --- |
| `encryption='tls'` | STARTTLS |
| `encryption='ssl'` | SMTPS |
| null (the default) or another value | Empty SMTPSecure and AutoTLS disabled |
| `timeoutSeconds=10` | PHPMailer timeout |
| `charset='UTF-8'`, `debugLevel=0` | Default character set/debug level |

<a id="host-identity"></a>

## Host identity: Message-ID and EHLO — 1.4.0

PHPMailer names the sending client itself, and uses that name as the domain of the generated `Message-ID` header and as
the argument of `EHLO` (and of `HELO`, when the server rejects `EHLO`). It picks `SERVER_NAME` and, in a worker (no web
request), the machine's own name. **By default the transport leaves this as it is, so the machine's own name can appear in
the `Message-ID` of every message you send and in the `EHLO` sent to the SMTP server.** Set the optional `hostname`
([ADR-014](../ADR-014-Transport-Host-Identity.md), accepted by the owner) to avoid that, for example to the
sender's domain or a subdomain of it (see *Choosing the value* below):

| Configuration | Message-ID domain and EHLO/HELO name |
| --- | --- |
| `hostname=null` (the default) | unchanged: PHPMailer's own choice, `SERVER_NAME` or the machine's own name |
| `hostname='mail.example.com'` | that name, lower case, in both places |

**Choosing the value.** Some servers refuse a client whose `EHLO`/`HELO` names one of their own hosted domains. When you
send through a provider's SMTP submission server that also hosts the sender's domain, prefer a subdomain you control that is
not hosted there as email, for example `mailer.example.com`, over the sender's domain itself. Before relying on a value, send
one test message through your server and check delivery, the `Message-ID` and the `Received` headers of what arrives. The relay
may still record the client's IP address and reverse-DNS name in `Received`; that is outside this library's control. This is
advice, not a guarantee: what a server accepts is its own policy, and the name you choose is also the SPF identity described below.

`SERVER_NAME` and the machine's own name are not used when `hostname` is set. The name used is an ASCII fully qualified
domain name of at least two labels, in lower case. A name with non-ASCII characters is first converted to its ASCII
(punycode) form when `ext-intl` is loaded, and the validation runs on that ASCII result; without `ext-intl` such a name is
rejected, and you supply the ASCII form yourself. The DTO throws `InvalidArgumentException` at construction when the result
is not such a name (a single label, an IP address or literal, a trailing dot, whitespace, an underscore or another
character), and it does not trim the value. The rule decides only what this library accepts; it is no promise that a relay
accepts the name. Setting it does not change the envelope sender or the `From` header, which stay the configured address.

What this does and does not guarantee. With `hostname=null`, `send()` has no new validation and no new failure. With an
explicit value the check happens once, at construction, and `send()` adds none; but the SMTP server then sees a different
`EHLO`/`HELO` identity and may refuse the connection or the message because of it (a relay that allow-lists `EHLO` names, or
requires the name to resolve), which surfaces as the usual `EmailTransportException`. The `EHLO`/`HELO` name is also a
separate SPF identity: [RFC 7208 section 2.3](https://www.rfc-editor.org/rfc/rfc7208.html#section-2.3) recommends that receivers check it, so an explicit name can change that
result as well as relay acceptance, in either direction. Publishing and checking the records for the name you choose is
your job; this library does not evaluate or publish SPF, DKIM or DMARC. What an SMTP relay copies from `EHLO` into the
headers it adds is the relay's own behavior.

The readonly DTO does not enforce mandatory encryption, validate a provider's TLS policy or prevent
plaintext configuration. Set `tls`/`ssl` explicitly with the correct endpoint/port. Do not log credentials
or expose SMTP debug output to customers. Configure secrets through your application, not committed
examples; the package does not supply an environment loader.

PHPMailer and other caught failures are wrapped as `EmailTransportException`. A returned call is not
a mailbox arrival/read receipt. Timeouts can be ambiguous, and retries may send again. The transport
sets no plain-text alternative and does not itself escape arbitrary HTML supplied to it.

<a id="phpmailer-69-and-7"></a>

## PHPMailer 6.9 and 7 — 1.3.0

Version 1.2.0 accepts `phpmailer/phpmailer` `^6.9`. Version 1.3.0 accepts
`^6.9 || ^7.0`. The transport creates its own `PHPMailer` (it does
not subclass it) and uses only `isSMTP()`, `SMTPDebug`, `Host`, `SMTPAuth`, `Username`, `Password`,
`SMTPSecure` with `ENCRYPTION_STARTTLS`/`ENCRYPTION_SMTPS`, `SMTPAutoTLS`, `Port`, `Timeout`, `CharSet`,
`setFrom()`, `addAddress()`, `addReplyTo()`, `isHTML()`, `Subject`, `Body`, `send()` and
`PHPMailer\PHPMailer\Exception`. Those two releases never set `Hostname`; the [host identity](#host-identity) setting added in 1.4.0
is the only code that does, and only when `hostname` is configured. PHPMailer 7.0.0 is 6.11.1 with a major version, so 7.x carries 6.11's
changes too. What 7.x changes on the sending path, and why the transport is unaffected:

| PHPMailer change | Effect on this transport |
| --- | --- |
| 7.0.0: `lang()`, `setLanguage()`, `$language` are static (child classes) | none: no subclass, no language calls |
| 6.11.0 (in 7.x): the protected `ReplyTo` array has a new format (child classes) | none: Reply-To goes through `addReplyTo()` |
| 7.1.0: strict checks on `Encoding` values (case-insensitive since 7.1.1) | none: `Encoding` is not set |
| 7.1.0: line breaks stripped from `XMailer`, `ContentType`, `CharSet` | `CharSet` comes from configuration; only a value containing line breaks changes |
| 7.1.0: `MessageDate` validated; no crash when `Mailer` is empty | none: neither is set by hand (`isSMTP()` sets `Mailer`) |
| 7.2.0: XCLIENT expects 220 and `xtext`-encodes raw values (a stated BC break) | none: XCLIENT is not used |
| 7.2.0: long address headers folded; no `QUIT` after a connection lost during `DATA` | headers stay valid; a failed send still throws, wrapped as `EmailTransportException` |
| 7.0.1, 7.2.0, 6.11.0: XOAUTH2 handling, S/MIME line endings, CIDs in `msgHTML()`, qmail, `parseAddresses()` and `pcre8` deprecations | none: not used |

The 1.3.0 CI sends through the transport to an isolated test SMTP server on PHPMailer 6.9.0
and on the latest 7.x, and checks the delivered sender, recipient, Reply-To, UTF-8 subject, HTML body and `X-Mailer`.

<a id="phpmailer-741-or-later"></a>

## PHPMailer 7.4.1 or later — 1.4.0

Version 1.4.0 declares `phpmailer/phpmailer` `^7.4.1` ([ADR-013](../ADR-013-PHPMailer-Security-Floor.md),
accepted by the owner). PHPMailer 7.4.0 is the first release that fixes eight security advisories affecting every
earlier release (here: 6.x and 7.0.0–7.3.0), and PHPMailer published no 6.x release with those fixes (6.12.0 is the
last 6.x release), so a range that keeps 6.x cannot be secure. There are two floors. The security-fix floor is 7.4.0,
and 7.4.0 itself is not affected. The accepted floor, where this package's range starts, is 7.4.1: the code of the two
is the same for PHP 8.2 and later, but the 7.4.0 tree reports itself as 7.3.0 (`PHPMailer::VERSION` and the `X-Mailer`
header) and its git tag was moved after Packagist indexed it, while 7.4.1 is the first release where the Packagist
artifact, the tag and the runtime version string agree. PHPMailer 7.x needs the same PHP (5.5 or later), `ext-ctype`, `ext-filter` and `ext-hash` as 6.x,
so the supported PHP 8.2+ range is unchanged, and moving the floor does not change the public API
(`EmailTransportInterface`, `SmtpEmailTransport`, `EmailTransportConfigDTO`). Version 1.4.0 separately adds the
optional `hostname` to `EmailTransportConfigDTO` ([host identity](#host-identity)): the interfaces, the default behavior and
existing callers are unaffected by it.

| Upstream advisory (fixed in 7.4.0) | Affects | Reachable through this transport? |
| --- | --- | --- |
| [GHSA-48ww-9fvv-776g](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-48ww-9fvv-776g): data sent before TLS starts is read as session data after STARTTLS | all releases up to 7.3.0 | yes, with `encryption='tls'`: the fixed client aborts the connection instead |
| [GHSA-jr68-w5cp-4rp7](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-jr68-w5cp-4rp7): IDN domain punycoded with the wrong `CharSet` | 5.2.14 and later, up to 7.3.0 | only with a non-UTF-8 `charset`; the DTO default is `UTF-8` |
| [GHSA-wpxm-6j67-ccr4](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-wpxm-6j67-ccr4): display-name address injection in SMTPUTF8 mode | 6.10.0 up to 7.3.0 | narrowly, for the `From` display name: see [the display-name advisory](#display-name-advisory-ghsa-wpxm-6j67-ccr4) below |
| [GHSA-jqw7-rprw-3x24](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-jqw7-rprw-3x24), [GHSA-6p6c-7gc2-3mpg](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-6p6c-7gc2-3mpg): attachment name and MIME type | every release up to 7.3.0 | no: the transport adds no attachments |
| [GHSA-m63c-qqvj-57cp](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-m63c-qqvj-57cp), [GHSA-69mx-xjj2-3m35](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-69mx-xjj2-3m35): `Priority` and DKIM properties | every release up to 7.3.0 | no: neither is set |
| [GHSA-8pm4-gwh7-hq8h](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-8pm4-gwh7-hq8h): `html2text()` regular-expression backtracking | every release up to 7.3.0 | no: the transport never converts HTML to text |

<a id="display-name-advisory-ghsa-wpxm-6j67-ccr4"></a>

**Display-name advisory (GHSA-wpxm-6j67-ccr4).** The transport calls `setFrom($fromAddress, $fromName)`, so a display
name does reach a header, but only that one: To and Reply-To are added without a display name. PHPMailer switches to
SMTPUTF8 mode when the charset is UTF-8 and an address has a non-ASCII local part, and the recipient address can do
that. In that mode, releases up to 7.3.0 write the `From` display name into the header without quoting, so a configured
`fromName` containing `<`, `>` or `,` (a plain `Acme, Billing` is enough) is rendered as extra mailboxes in `From`.
Checked through the transport itself against a local capture server, with the name `Acme <ceo@evil.test>, Billing`:
6.12.0 and 7.3.0 send `From: Acme <ceo@evil.test>, Billing <noreply@example.test>`, 7.4.1 sends
`From: "Acme <ceo@evil.test>, Billing" <noreply@example.test>`; with an ASCII recipient every version quotes the name. The limits of the impact: `fromName` is operator configuration (`EmailTransportConfigDTO`),
not recipient input, so a recipient cannot choose it, and the SMTP envelope (`MAIL FROM`, `RCPT TO`) is built from the
validated addresses, so no extra recipient receives mail. The effect is limited to how the `From` header is displayed
(extra mailboxes shown beside the sender), and only when the configured name contains such characters; it is not header-line
injection and it delivers to no additional recipient. The `mail`, `sendmail` and `qmail` transports, where the advisory's
worst case sits, are not used by this package.

Most of the other advisories are not reachable through `SmtpEmailTransport` as it is configured today. The range still
excludes every
affected release, because the declared range is what protects an installation whose Composer cannot block advisories
(before 2.9, or with `policy.advisories.block` off) and what protects code that uses PHPMailer beside this package.
`tests/Unit/PhpMailerConstraintTest.php` fails if the range admits a release below the floor, and the CI matrix runs
the suite, including the real-SMTP test, on 7.4.1 and on the latest release the range allows, and also runs
`composer audit --locked --no-dev`.
