# ADR-013: PHPMailer security floor

**Status:** PROPOSED, awaiting owner acceptance. It changes a runtime dependency range and so drops PHPMailer 6.x
for consumers; it is not shipped in any release.

**Date:** 2026-12-05

**Related:** [Issue #25](https://github.com/Maatify/email-delivery/issues/25),
[transport book](book/transport.md#phpmailer-741-or-later), [upgrade guide](upgrade.md#phpmailer-741-or-later)

## Context

Published 1.3.0 and `main` declared `phpmailer/phpmailer` `^6.9 || ^7.0`. On 2026-12-04 PHPMailer published 7.4.0,
a security release that fixes eight advisories, followed the same day by 7.4.1.

- Sources: the [7.4.0 release notes](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.0) and the eight
  repository advisories they link, PHPMailer's `SECURITY.md` and changelog, and Packagist's metadata.
- Affected versions: the advisories' machine-readable ranges are inconsistent (several stop at 7.1.1, the release
  their reporters tested), but PHPMailer's own `SECURITY.md` names 7.3.0 as the last affected release of the seven advisories it lists
  (6.10.0 as the first for the SMTPUTF8 one, 5.2.14 for the IDN one) and the 7.4.0 release notes list the `html2text()`
  one as fixed too. Proofs of concept for the attachment name, SMTPUTF8 address list, `Priority`,
  attachment MIME type and DKIM advisories reproduced on 6.12.0, 7.0.0 and 7.3.0 (all but the SMTPUTF8 one also on
  6.9.0, which predates SMTPUTF8) and not on 7.4.0 or 7.4.1. The STARTTLS and `html2text()` fixes were confirmed in the
  source difference between 7.3.0 and 7.4.0; the IDN advisory depends on the configured `CharSet`.
- No 6.x fix: 6.12.0 (2025-10-15) is the last 6.x release, PHPMailer's `6.12.0` branch equals that tag, and no
  advisory or changelog names a 6.x fix.
- Composer 2.9 and later refuses to install releases with advisories by default, but that is the consumer's Composer
  and configuration: with an older Composer or `policy.advisories.block` off, the range alone decides.
- 7.4.0 and 7.4.1 contain the same code for PHP 8.2 and later. The 7.4.0 tree reports itself as 7.3.0
  (`PHPMailer::VERSION` and the `X-Mailer` header), and its git tag was moved after Packagist indexed it. 7.4.1 changes
  only the version constants.
- PHPMailer 7.x requires PHP 5.5 or later, `ext-ctype`, `ext-filter` and `ext-hash`, the same as 6.x.

## Decision

1. Declare `phpmailer/phpmailer` `^7.4.1`. This excludes every affected release and every 6.x release, is a range
   rather than an exact pin, and stops at the next major version as before.
2. Do not retain 6.x: no 6.x release is fixed, and a range that admits one leaves a known advisory installable.
3. Floor at 7.4.1, not 7.4.0, for the reasons above. A lowest-versions resolution then installs a release whose
   `X-Mailer` header matches Composer's version, which the real-SMTP test asserts.
4. Keep the public transport contract (`EmailTransportInterface`, `SmtpEmailTransport`, `EmailTransportConfigDTO`),
   the PHP requirement (`^8.2`) and the transport's use of PHPMailer unchanged.
5. Guard it: `tests/Unit/PhpMailerConstraintTest.php` fails when the declared range admits a known affected release
   (or 7.4.0), stops admitting the floor and later compatible releases, or no longer matches the lowest CI leg. CI runs
   the full suite on the floor and on the latest release the range allows, then `composer audit --locked --no-dev`.
   No advisory is ignored or suppressed anywhere.

## Consequences

- An application that requires PHPMailer 6.x (for example `^6.9`) cannot install the next release of this package until
  it moves to `^7.4.1`. This is a deliberate narrowing, so the release number is the owner's decision (see the pull
  request).
- Published 1.3.0 keeps its `^6.9 || ^7.0` range and its advisories; releases are immutable.
- When PHPMailer publishes a further security release, raise the floor and the guard's constants together.
- Other direct dependencies also declare ranges whose lower end predates fixed versions (Twig `^3.0` is one).
  They are not part of this decision.

## Alternatives considered

- **`^6.9.x || ^7.4.1` or any 6.x kept:** rejected, no 6.x release is fixed.
- **`^7.4.0`:** same code, but the 7.4.0 tree reports 7.3.0 and its tag moved; rejected for the reasons above.
- **An exact pin or `~7.4.1`:** rejected as an unnecessary pin; later compatible 7.x releases stay installable.
- **Relying on Composer's advisory blocking:** rejected, it is the consumer's setting and Composer version.
