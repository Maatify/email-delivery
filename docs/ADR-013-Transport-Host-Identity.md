# ADR-013: The name the SMTP transport gives itself

**Status:** PROPOSED, AWAITING THE OWNER'S ACCEPTANCE. Implemented on the branch of
[issue #26](https://github.com/Maatify/email-delivery/issues/26); not accepted, merged or released. Release allocation is the owner's decision.

**Date:** 2026-12-05

**Related:** [Issue #26](https://github.com/Maatify/email-delivery/issues/26),
[SMTP transport](book/transport.md), [Configure SMTP](how-to/configure-smtp.md)

## Context

`SmtpEmailTransport::send()` did not tell PHPMailer what to call itself. PHPMailer then picks a name by its own
precedence: its `Hostname` property, else `$_SERVER['SERVER_NAME']`, else the machine's own name (`gethostname()`),
else `php_uname('n')`, and `localhost.localdomain` when that name is not a valid host. A worker runs from the command
line, where there is no `SERVER_NAME`, so the machine's own name was chosen. That one name feeds two places:

- the domain of the generated `Message-ID` header (`<unique@name>`), which every recipient receives; and
- the argument of `EHLO`, and of `HELO` when the server rejects `EHLO`, which the SMTP server receives and may copy
  into a `Received:` header it adds. What a relay copies is relay behaviour; this library does not control it.

Both were reproduced against the published code with the real transport and a local SMTP server that records what it
receives: on the command line both followed the machine's own name; in a web request both followed `SERVER_NAME`;
and the `HELO` fallback carried the same name. Sender authentication (SPF, DKIM, DMARC) is unaffected: the problem is
that an internal host name is disclosed to every recipient and that the `Message-ID` domain does not match the
`From` domain. The same precedence code exists in PHPMailer 6.9.0 and 7.x; the reproduction ran on 7.4.1.

## Decision

1. **A new optional setting, `EmailTransportConfigDTO::$hostname`** (`?string`, default `null`, the last constructor
   argument). It is the name this client gives itself, and it drives both the `Message-ID` domain and the `EHLO`/`HELO`
   name. It is named `hostname`, as PHPMailer's property is, and not `messageIdDomain`, because it also drives `EHLO`.
2. **Default: the domain of `fromAddress`**, the part after its last `@`. The machine's own name and `SERVER_NAME` are
   never consulted. The transport sets PHPMailer's `Hostname`, a supported public property on 6.x and 7.x, which
   `serverHostname()` reads before anything else, and PHPMailer keeps generating the unique part of the `Message-ID`.
3. **One rule for an explicit value and for a derived one:** an ASCII fully qualified domain name of at least two labels,
   each 1 to 63 letters, digits and inner hyphens, at most 253 characters in all, stored in lower case.
   RFC 5321 section 4.1.1.1 asks a client for its fully qualified domain name in `EHLO`. Rejected: a single label, an IP
   address or address literal, a trailing dot, any whitespace or control character, a character outside that set and
   a numeric last label. A Unicode name is converted with `idn_to_ascii` (UTS46, the flags PHPMailer uses for the domain
   of an address) when `ext-intl` is loaded, and rejected, with a message to supply the ASCII form, when it is not.
   The rule is strict because PHPMailer silently replaces a name it does not accept with `localhost.localdomain`,
   and a configuration error should be loud.
4. **An explicit value is validated when the DTO is constructed** and throws `InvalidArgumentException`. Whitespace is
   rejected, not trimmed. The message names the setting and never echoes the value.
5. **A derived value is validated when `send()` runs**, after PHPMailer accepted the From address, and a failure throws
   `EmailTransportException` before any connection is opened. It never falls back to the machine's own name. The DTO
   cannot validate `fromAddress` at construction without breaking callers that build a DTO it never sends with.
   A From address PHPMailer itself rejects fails as before, with the PHPMailer message.
6. **One more value is out of scope:** a separate `EHLO` setting (`ehloName`, defaulting to this value). It would
   matter only to a relay that insists on the sending host's real name while the `Message-ID` must carry the sender
   domain. It can be added later as one more optional argument without changing this decision.

## Consequences

- **Additive API.** `EmailTransportInterface`, `SmtpEmailTransport::__construct()` and `send()` are unchanged.
  `EmailTransportConfigDTO` gains one trailing optional argument; positional and named callers keep working.
  The new class that holds the rule is under `Transport/Internal` and is not a consumer API.
- **Behaviour change with no configuration change.** For every consumer, the `Message-ID` domain and the `EHLO` name
  switch from the machine's own name to the sender domain. Anyone who relies on the old name sets `hostname` to it
  explicitly, which restores it. A relay that keeps an allow-list of `EHLO` names, or checks that the name resolves,
  needs a name it accepts: the sender domain normally resolves, and `hostname` is the escape.
- **A From domain that is not a valid fully qualified domain name now fails at `send()`** with an
  `EmailTransportException` that points at `hostname`, where it used to send. PHPMailer already rejects a From domain
  that is a single label. What remains is an address literal such as `user@[192.0.2.1]`, and a domain that is not
  UTF-8 or, without `ext-intl`, not ASCII; `hostname` makes those work.
- **Release impact.** A new public optional setting and a changed default are a minor version change under
  SemVer. The owner decides the version and whether it ships together with the dependency fix of issue #25.
- **Evidence.** `tests/Unit/SmtpEmailTransportIdentityTest.php` sends through the real transport to an in-test SMTP
  server and asserts the bytes received: the `Message-ID` domain, the `EHLO`/`HELO` argument and the envelope sender.
  `tests/Unit/TransportHostnameTest.php` covers the rule, including the path without `ext-intl`.

## Alternatives considered

- **Set only `Message-ID`**, leaving `EHLO` alone: fixes what recipients see and leaves the machine's own name on the wire.
- **Two settings now** (`messageIdDomain` and `ehloName`): more public surface than the issue needs; deferred, see decision 6.
- **Set PHPMailer's `MessageID` property** instead of `Hostname`: the library would generate the unique part itself, and
  PHPMailer silently falls back to the machine's own name when the value does not match its pattern.
- **Trim or repair an explicit value:** hides a configuration error that PHPMailer would then turn into `localhost.localdomain`.
- **Fall back to the machine's own name when derivation fails:** this is the behaviour the issue reports.
