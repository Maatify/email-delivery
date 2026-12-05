# ADR-014: An opt-in name for the SMTP transport

**Status:** ACCEPTED FOR 1.4.0. The owner accepted this ADR on 2026-12-05 in
[their decision on the pull request](https://github.com/Maatify/email-delivery/pull/27#issuecomment-7445807037): the new behavior is opt-in and the
default stays as it is, which differs on purpose from the default the original
[issue #26](https://github.com/Maatify/email-delivery/issues/26) suggested. Acceptance is not permission to release.
The change was merged to `main` in [pull request #27](https://github.com/Maatify/email-delivery/pull/27); release
authorization is a separate decision that this ADR does not make, and it does not authorize a tag, a release or publication.

**Date:** 2026-12-05

**Related:** [Issue #26](https://github.com/Maatify/email-delivery/issues/26),
[SMTP transport](book/transport.md), [Configure SMTP](how-to/configure-smtp.md)

## Context

`SmtpEmailTransport::send()` does not tell PHPMailer what to call itself. PHPMailer then picks a name by its own
precedence: its `Hostname` property, else `$_SERVER['SERVER_NAME']`, else the machine's own name (`gethostname()`),
else `php_uname('n')`, and `localhost.localdomain` when that name is not a valid host. A worker runs from the command
line, where there is no `SERVER_NAME`, so the machine's own name is chosen. That one name feeds two places:

- the domain of the generated `Message-ID` header (`<unique@name>`), which every recipient receives; and
- the argument of `EHLO`, and of `HELO` when the server rejects `EHLO`, which the SMTP server receives and may copy
  into a `Received:` header it adds. What a relay copies is relay behavior; this library does not control it.

Both were reproduced against the published code with the real transport and a local SMTP server that records what it
receives: on the command line both followed the machine's own name; in a web request both followed `SERVER_NAME`;
and the `HELO` fallback carried the same name. The envelope sender and the `From` header were correct and are not part of
this decision. The problem is that an internal host name can be disclosed to every recipient and that the `Message-ID`
domain need not match the `From` domain. The reproduction ran on PHPMailer 7.4.1, the floor the package now requires ([ADR-013](ADR-013-PHPMailer-Security-Floor.md)). Before this
decision the transport had no setting that stops it.

## Decision

1. **A new optional setting, `EmailTransportConfigDTO::$hostname`** (`?string`, default `null`, the last constructor
   argument). It is the name this client gives itself, and it drives both the `Message-ID` domain and the `EHLO`/`HELO`
   name. It is named `hostname`, as PHPMailer's property is, and not `messageIdDomain`, because it also drives `EHLO`.
2. **Opt-in: when it is `null`, nothing changes.** The transport does not touch PHPMailer's `Hostname`, so the
   `Message-ID` domain and the `EHLO`/`HELO` name come from PHPMailer's own resolution, exactly as before: no derivation from
   `fromAddress`, no new validation and no new failure in `send()`. The documentation says plainly that by default the machine's own name can
   appear in both places, and recommends setting `hostname`, for example to the sender's domain.
3. **When it is set,** the transport sets PHPMailer's `Hostname` to it, a public property of PHPMailer that
   `serverHostname()` reads before anything else. PHPMailer keeps generating the unique part of the `Message-ID`.
   The machine's own name and `SERVER_NAME` are then not used.
4. **One strict rule for the value:** an ASCII fully qualified domain name of at least two labels, each 1 to 63
   letters, digits and inner hyphens, at most 253 characters in all, stored in lower case.
   RFC 5321 section 4.1.1.1 asks a client for its fully qualified domain name in `EHLO`. Rejected: a single label, an IP
   address or address literal, a trailing dot, any whitespace or control character, a character outside that set and
   a numeric last label. A name with non-ASCII characters is converted with `idn_to_ascii` (UTS46, the flags PHPMailer uses
   for the domain of an address) when `ext-intl` is loaded, and the rule above is then applied to the ASCII result; when
   `ext-intl` is not loaded it is rejected, with a message to supply the ASCII form. The rule says only what this library
   accepts; it is no promise that a relay accepts the name.
   The rule is strict because PHPMailer silently replaces a name it does not accept with `localhost.localdomain`,
   and a configuration error should be loud.
5. **The value is validated when the DTO is constructed** and throws `InvalidArgumentException`. Whitespace is
   rejected, not trimmed. The message names the setting and never echoes the value. `send()` adds no validation of its own:
   with `hostname` left `null` nothing new happens there at all, and with an explicit value `send()` only passes on the name
   that was already validated. A relay may still refuse the connection or the message because of that name, which
   surfaces as the usual `EmailTransportException` (see the guarantee boundaries below).
6. **Out of scope:** a separate `EHLO` setting (`ehloName`, defaulting to this value). It would matter only to a relay
   that insists on the sending host's real name while the `Message-ID` must carry another domain. It can be added later as
   one more optional argument without changing this decision.

## Consequences

- **Additive API, no behavior change by default.** `EmailTransportInterface`, `SmtpEmailTransport::__construct()` and
  `send()` are unchanged. `EmailTransportConfigDTO` gains one trailing optional argument; positional and named callers keep
  working. A caller that does not set it keeps PHPMailer's own choice of name: the transport still leaves `Hostname`
  alone. The tests prove that choice (the `Message-ID` domain and the `EHLO`/`HELO` name equal what PHPMailer resolves
  itself); they do not compare whole messages, whose unique ids and dates differ on every send. The class that holds the
  rule is under `Transport/Internal` and is not a consumer API.
- **Privacy is not on by default.** Until an application sets `hostname`, the machine's own name (or `SERVER_NAME`) can
  still appear in the `Message-ID` of every message and in `EHLO`. An application can pass a value, for example the
  domain of its sender address or a new configuration key of its own. A relay that keeps an allow-list of `EHLO`
  names, or checks that the name resolves, needs a name it accepts before it is set.
- **Guarantee boundaries.** This decision controls which name PHPMailer is given; it does not make that name acceptable to
  anyone else. With `hostname` left `null` the choice is PHPMailer's own, unchanged. With an explicit value that value, once
  validated, names the `Message-ID` domain and the `EHLO`/`HELO` argument. The `EHLO`/`HELO` name is a separate identity
  that receivers can check: [RFC 7208 section 2.3](https://www.rfc-editor.org/rfc/rfc7208.html#section-2.3) recommends an
  SPF check of the `HELO` identity, and some relays allow-list the name or check that it resolves. An explicit `hostname`
  can therefore change the result of such a check, or whether a relay accepts the connection or the message, in either
  direction. Publishing and checking the records of the chosen name is the operator's job: this library does not
  evaluate or publish SPF, DKIM or DMARC and does not take that on. The envelope sender and the `From` header are not
  changed by this setting.
- **Release impact.** A new public optional setting with no default change is a minor version change under SemVer.
  The owner's decision is that the release carrying it is 1.4.0 ([ADR-013](ADR-013-PHPMailer-Security-Floor.md)), the
  release that also carries the PHPMailer floor of issue #25; this ADR does not authorize a release.
- **Evidence.** `tests/Unit/SmtpEmailTransportIdentityTest.php` sends through the real transport to an in-test SMTP
  server and asserts the bytes received: that the default is unchanged (the name PHPMailer resolves on its own), and that
  an explicit value names the `Message-ID` domain and the `EHLO`/`HELO` argument. `tests/Unit/TransportHostnameTest.php`
  covers the rule, including the path without `ext-intl`.

## Alternatives considered

- **Change the default** to the sender's domain (derived from `fromAddress`) for everyone, the first proposal: rejected by
  the owner. It would change what every consumer sends, the `Message-ID` domain and the `EHLO` name, without a
  configuration change; it can break a relay that allow-lists `EHLO` names or a consumer that reads the `Message-ID`
  domain; and it needs a new `send()` failure for a From domain that is not a valid name.
- **Set only `Message-ID`**, leaving `EHLO` alone: fixes what recipients see and leaves the machine's own name on the wire.
- **Two settings now** (`messageIdDomain` and `ehloName`): more public surface than the issue needs; deferred, see decision 6.
- **Set PHPMailer's `MessageID` property** instead of `Hostname`: the library would generate the unique part itself, and
  PHPMailer silently falls back to the machine's own name when the value does not match its pattern.
- **Trim or repair the value:** hides a configuration error that PHPMailer would then turn into `localhost.localdomain`.
