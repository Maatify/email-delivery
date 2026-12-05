# ADR-013: PHPMailer security floor

**Status:** ACCEPTED, not yet released. The owner accepted this ADR on 2026-12-05, including dropping PHPMailer 6.x for
consumers (it changes a runtime dependency range). The owner also decided on 2026-12-05 that the next release is 1.4.0
(a minor release: the dependency contract narrows while the PHP requirement and the public API do not). This
records those decisions; the release authorization is a separate decision that this ADR does not make, and no version
bump, tag or release is part of it. It is not shipped in any release.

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
  (`PHPMailer::VERSION` and the `X-Mailer` header), and its git tag was moved after Packagist indexed it: Packagist's
  `v7.4.0` is commit `3ad2c5e82c`, the GitHub tag `v7.4.0` now points to `04af81495e` (three later commits: a lint path,
  an openssl test configuration and a PHP 5.5-only host check). 7.4.1 (`4ddb1d8485`, identical on Packagist and as a tag)
  changes only the version constants.
- PHPMailer 7.x requires PHP 5.5 or later, `ext-ctype`, `ext-filter` and `ext-hash`, the same as 6.x.

| Advisory | Severity (upstream) | Affected range as published | Fixed | Source |
| --- | --- | --- | --- | --- |
| GHSA-48ww-9fvv-776g: data buffered before TLS starts is read as session data after STARTTLS | low (CVSS 3.7) | <= 7.3.0 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-48ww-9fvv-776g) |
| GHSA-jr68-w5cp-4rp7: IDN domain punycoded with the wrong `CharSet` | medium | >= 5.2.14 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-jr68-w5cp-4rp7) |
| GHSA-wpxm-6j67-ccr4: display-name address injection in SMTPUTF8 mode | medium | 7.1.1 in the field, >= 6.10.0 in the text | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-wpxm-6j67-ccr4) |
| GHSA-jqw7-rprw-3x24: backslash in attachment name | medium (CVSS 5.3) | <= 7.1.1 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-jqw7-rprw-3x24) |
| GHSA-6p6c-7gc2-3mpg: CRLF in attachment MIME type | medium (CVSS 5.4) | >= 6.0.0, < 7.1.2 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-6p6c-7gc2-3mpg) |
| GHSA-m63c-qqvj-57cp: CRLF in `Priority` | medium | <= 7.1.1 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-m63c-qqvj-57cp) |
| GHSA-69mx-xjj2-3m35: CRLF in DKIM properties | medium | <= 7.1.1 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-69mx-xjj2-3m35) |
| GHSA-8pm4-gwh7-hq8h: `html2text()` regular-expression backtracking | medium (CVSS 5.3) | <= 7.1.1 | 7.4.0 | [advisory](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-8pm4-gwh7-hq8h) |

Upstream had assigned no CVE identifiers when these were published (the 7.4.0 release notes say so). Release notes:
[v7.4.0](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.0) and [v7.4.1](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.1).

## Decision

1. Declare `phpmailer/phpmailer` `^7.4.1`. This excludes every affected release (6.x and 7.0.0–7.3.0) and 7.4.0, is a
   range rather than an exact pin, and stops at the next major version as before. There are two floors: the
   security-fix floor is 7.4.0, the first release that contains the fixes (7.4.0 itself is not affected), and the
   accepted floor, where the range starts, is 7.4.1.
2. Do not retain 6.x: no 6.x release is fixed, and a range that admits one leaves a known advisory installable.
3. Accept from 7.4.1, not 7.4.0, for the packaging reasons above (not because 7.4.0 is affected). A lowest-versions
   resolution then installs a release whose `X-Mailer` header matches Composer's version, which the real-SMTP test asserts.
4. Keep the public transport contract (`EmailTransportInterface`, `SmtpEmailTransport`, `EmailTransportConfigDTO`),
   the PHP requirement (`^8.2`) and the transport's use of PHPMailer unchanged.
5. Guard it: `tests/Unit/PhpMailerConstraintTest.php` fails when the declared range admits a known affected release
   or 7.4.0, stops admitting the accepted floor and later compatible releases (an exact pin or a `~` range), continues
   past the next major version, admits a different set of releases than `^7.4.1` (compared by mutual containment with
   Composer Semver's `Intervals`, so carving a release out of the middle is caught while a different spelling of the
   same range is not), or when the lowest CI leg is not exactly the floor or the latest CI leg is not exactly
   the declared range. Negative controls in the test show that each of those is detected. CI runs the full suite on the
   floor and on the declared range (the latest release it allows), checks that the resolved release satisfies the leg
   exactly (not by prefix), then runs `composer audit --locked --no-dev`. No advisory is ignored or suppressed anywhere.

## Consequences

- An application that requires PHPMailer 6.x (for example `^6.9`) cannot install the next release of this package until
  it moves to `^7.4.1`. This is a deliberate narrowing. The release number, 1.4.0 (minor), is the owner's decision of 2026-12-05 and
  reflects the nature of the change (a narrowed dependency contract; the PHP requirement and the public API are
  unchanged). The number does not resolve the conflict: under any number, an installation whose own constraint allows
  only PHPMailer 6.x stays on 1.3.0 (Composer resolves to the newest release it can satisfy, for example under
  `maatify/email-delivery:^1.3`) until that constraint allows `^7.4.1`.
- Published 1.3.0 keeps its `^6.9 || ^7.0` range and its advisories; releases are immutable.
- When PHPMailer publishes a further security release, raise the floor and the guard's constants together.
- Other direct dependencies also declare ranges whose lower end predates fixed versions (Twig `^3.0` is one).
  They are not part of this decision.

## Alternatives considered

- **`^6.9.x || ^7.4.1` or any 6.x kept:** rejected, no 6.x release is fixed.
- **`^7.4.0`:** the security-fix floor, same code and not affected, but the 7.4.0 tree reports 7.3.0 and its tag moved;
  rejected for the reasons above.
- **An exact pin or `~7.4.1`:** rejected as an unnecessary pin; later compatible 7.x releases stay installable.
- **Relying on Composer's advisory blocking:** rejected, it is the consumer's setting and Composer version.
