<div align="center">

# Maatify Email Delivery

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Stable-blue)](https://packagist.org/packages/maatify/email-delivery) [![Latest Version](https://img.shields.io/packagist/v/maatify/email-delivery.svg)](https://packagist.org/packages/maatify/email-delivery) [![PHP](https://img.shields.io/badge/PHP-%5E8.2-8892BF)](composer.json) [![License](https://img.shields.io/badge/License-MIT-green)](LICENSE) [![PHPStan](https://img.shields.io/badge/PHPStan-Level%20Max-4E8CAE)](https://github.com/Maatify/email-delivery/actions/workflows/ci.yml) [![CI](https://github.com/Maatify/email-delivery/actions/workflows/ci.yml/badge.svg)](https://github.com/Maatify/email-delivery/actions/workflows/ci.yml)

[![Packagist](https://img.shields.io/badge/Packagist-maatify%2Femail--delivery-F28D1A)](https://packagist.org/packages/maatify/email-delivery) [![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/email-delivery.svg)](https://packagist.org/packages/maatify/email-delivery) [![Total Downloads](https://img.shields.io/packagist/dt/maatify/email-delivery.svg)](https://packagist.org/packages/maatify/email-delivery) [![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify) [![Install](https://img.shields.io/badge/Install-Composer-blue)](https://packagist.org/packages/maatify/email-delivery)

[![Documentation](https://img.shields.io/badge/Documentation-Index-blue)](docs/README.md) [![Usage Guide](https://img.shields.io/badge/Usage-Guide-blue)](docs/guides/USAGE_GUIDE.md) [![Examples](https://img.shields.io/badge/Examples-PHP-blue)](examples/README.md) [![Package Reference](https://img.shields.io/badge/Package-Reference-blue)](docs/reference/PACKAGE_REFERENCE.md) [![Keyed API Reference](https://img.shields.io/badge/Keyed%20API-Reference-blue)](docs/reference/idempotency.md) [![Changelog](https://img.shields.io/badge/Changelog-View-blue)](CHANGELOG.md) [![Security Policy](https://img.shields.io/badge/Security-Policy-important)](SECURITY.md)

A framework-independent PHP library for an encrypted email queue, Twig HTML rendering and SMTP
transport through PHPMailer. Applications enqueue work; a separately run worker attempts delivery.

</div>

---

At publication update on 2026-12-07, 1.4.1 became the latest published release (published 2026-12-07 UTC).
Its release-qualified source is `458e4e3f9d4d7e4153497776ee048ed328a100d0`; see the [publication record](docs/releases/1.4.1-publication.md)
for CI, release-artifact and external Composer verification evidence.

Release artifact target: **1.4.1**. Publication state **at qualification**: **unpublished**.
The latest externally published version **at qualification** is [1.4.0](https://github.com/Maatify/email-delivery/releases/tag/v1.4.0),
published on 2026-12-05 UTC and verified as an exact Composer dist installation (see its
[publication record](docs/releases/1.4.0-publication.md)). These facts preserve the historical qualification snapshot.

## Start here

- [Usage Guide](docs/guides/USAGE_GUIDE.md) and [root examples](examples/README.md)
- [Package Reference](docs/reference/PACKAGE_REFERENCE.md) — canonical supported contract and complete API inventory
- [Documentation map](docs/README.md)
- [Idempotency and receipt reference](docs/reference/idempotency.md) — the complete keyed API contract
- [Synthetic no-send recording](docs/reference/synthetic-recording.md) — encrypted inert storage and bounded maintenance
- [Install or upgrade the schema](docs/upgrade.md) — fresh and existing installations differ
- [Prepare the next release](docs/release-preparation.md)
- [Examples](examples/README.md), [how-to guides](docs/how-to/README.md), [architecture book](docs/book/README.md)
- [Security policy](SECURITY.md) and [security architecture description](SECURITY_AUDIT.md)

## Choose the enqueue contract

| Requirement | API | Result |
| --- | --- | --- |
| Each call intentionally creates another job | `EmailQueueWriterInterface::enqueue()` / `PdoEmailQueueWriter` | `void`; no request deduplication |
| Retrying one identified request must not create another job | `IdempotentEmailQueueWriterInterface::enqueueOnce()` / `PdoIdempotentEmailQueue` | A committed receipt; different content on the same key conflicts |
| Record an inert request without any email job | `SyntheticEmailRecorderInterface::record()` / `PdoSyntheticEmailStore` | Distinct synthetic record; never a delivery receipt |
| Observe an accepted keyed request | `EmailEnqueueReceiptReaderInterface::find(namespace, key)` | Scoped receipt or `null`; no recipient/context returned |

Keyed enqueue atomically stores a job and its durable receipt. Repeating the same namespace/key and
logical content returns the same receipt/job identity. It does **not** guarantee exactly-once SMTP or
mailbox arrival. Since 1.3.0 (and in 1.4.x), a job whose worker was interrupted after
claiming it is claimed again once its processing lease expires, so it may be sent twice (at-least-once).
Published 1.2.0 does not include that lease recovery behavior.

## Public Runtime API

| Capability | Supported entry points |
| --- | --- |
| Per-call queue insertion | `EmailQueueWriterInterface`, `PdoEmailQueueWriter` |
| Keyed acceptance and scoped observation | `IdempotentEmailQueueWriterInterface`, `EmailEnqueueReceiptReaderInterface`, `PdoIdempotentEmailQueue` |
| Inert recording and trusted cleanup | `SyntheticEmailRecorderInterface`, `SyntheticEmailMaintenanceInterface`, `PdoSyntheticEmailStore` |
| Rendering | `EmailRendererInterface`, `TwigEmailRenderer`, payload/rendered DTOs |
| Explicit SMTP call | `EmailTransportInterface`, `SmtpEmailTransport`, `EmailTransportConfigDTO` |
| One processing batch | `EmailQueueWorker` |

The [Package Reference](docs/reference/PACKAGE_REFERENCE.md) owns the complete supported inventory,
DTO fields, enum values, exceptions and behavioral boundaries. Internal helpers are not consumer API.

## Installation and dependencies

```bash
composer require maatify/email-delivery:1.4.1
```

The exact 1.4.1 version is available from Packagist. Historical qualification instructions: At qualification, install
`composer require maatify/email-delivery:1.4.0` until 1.4.1 was published; the command above supersedes it. The unpinned command `composer require maatify/email-delivery` resolves to the version Packagist offers at install time.

Version 1.4.1 requires PHP 8.2+, JSON and PDO, plus `maatify/crypto`, Twig, PHPMailer (`^7.4.1`), PSR-3 logging and
`symfony/polyfill-mbstring` (`mb_strcut` without the mbstring extension). Published 1.3.0 accepts PHPMailer `^6.9 || ^7.0`,
and published 1.2.0 requires `^6.9` and does not declare the polyfill directly; the PHPMailer range of 1.4.0 and later is not part of either.
Since 1.4.0 PHPMailer is `^7.4.1` only. PHPMailer published no 6.x release that fixes its December 2026
security advisories: 6.x and 7.0.0–7.3.0 are affected and 7.4.0 is the first fixed release. The accepted floor is 7.4.1
(7.4.0 is not affected, but reports itself as 7.3.0 and its tag moved), so 6.x and 7.0.0–7.4.0 are no longer accepted; see
[PHPMailer 7.4.1 or later](docs/book/transport.md#phpmailer-741-or-later) and
[ADR-013](docs/ADR-013-PHPMailer-Security-Floor.md).
The production keyed and synthetic storage paths use MySQL/MariaDB with `pdo_mysql` and the package-owned
[SQL files](schema/mysql). SQLite is used by legacy tests, not supported as keyed production storage.
Supply your application PDO, crypto provider/context provider, renderer, transport and logger through DI.
Monolog is not a package dependency.

Apply the [schema installation/upgrade](docs/upgrade.md) before adopting the keyed API. Do not run
all numbered SQL files on a fresh installation: the binding upgrade is for an existing legacy table.
The 1.3.0 worker claim index (`005`): fresh installs run 001, 002, then 005; legacy tables
without `enqueue_receipt_id` run 002, 003, then 005. If the installed schema already has the binding and
receipt table (whether from 001+002 or 002+003), apply only 005 and only when no equivalent claim index
exists. Optional `006` (also included in 1.3.0) indexes scoped batches; apply it after 005 only if you use them.

Synthetic recording uses an optional independent table and separate crypto domains. Its retention is
explicitly configured by the consumer; cleanup is scheduled externally. It provides no constant-time or
HTTP security guarantee. See the [full contract](docs/reference/synthetic-recording.md).

## Quick Usage

This function defines application wiring; including it does not connect or send mail. Its dependencies
must already be configured. See the [complete examples](examples/README.md) for construction,
explicit scheduling, receipt lookup and worker composition.

```php
use Maatify\EmailDelivery\Queue\DTO\EmailEnqueueReceiptDTO;
use Maatify\EmailDelivery\Queue\DTO\EmailEnqueueRequestDTO;
use Maatify\EmailDelivery\Queue\DTO\EmailQueuePayloadDTO;
use Maatify\EmailDelivery\Queue\IdempotentEmailQueueWriterInterface;

function queueWelcome(
    IdempotentEmailQueueWriterInterface $queue,
    string $authenticatedNamespace,
    string $stableRequestKey,
    string $recipient,
    string $name,
): EmailEnqueueReceiptDTO {
    return $queue->enqueueOnce(new EmailEnqueueRequestDTO(
        consumerNamespace: $authenticatedNamespace,
        requestKey: $stableRequestKey,
        entityType: 'user',
        entityId: null,
        recipientEmail: $recipient,
        payload: new EmailQueuePayloadDTO(['name' => $name], 'welcome', 'en'),
        senderType: 1,
    ));
}
```

Persist the key and intended content in the caller; do not generate a new key on every retry. Namespace
is a scope, not authentication. Derive it from the authenticated caller and keep PII/secrets out of keys.
The [reference](docs/reference/idempotency.md) defines canonical content, validation, transaction errors,
indefinite receipt/key retention and recovery with the same key on a fresh connection.

## Worker and delivery boundaries

`EmailQueueWorker::processBatch()` claims a bounded pending batch under row locks, commits the claim,
then decrypts/renders and calls the transport outside that transaction. Run it from your application's
supervised process using the [worker guide](docs/how-to/setup-worker.md).

New in 1.3.0: construct the worker with a connection factory, `Closure(): PDO`, so it can
replace a connection the server closed while a send was running. A `processing` row whose lease
expires (default 300 seconds, configurable) is claimed again; delivery is at-least-once. Worker connections
need exception error mode and autocommit enabled, and the claim index `005` keeps the claim's reads from
scanning the whole table. See the
[processing lease](docs/book/worker.md#processing-lease) and
[ADR-012](docs/ADR-012-Worker-Connection-Recovery-And-Processing-Lease.md).

Version 1.3.0 adds `processBatchByEntityType($entityType, $limit)` for a worker dedicated to one entity type in a
shared queue; it takes, reclaims and sends only rows of that type, and locks only candidates of that type
(a candidate whose type changes before the lock is not taken, though it can stay locked until the claim
ends). Optional schema `006` keeps its reads fast behind a large backlog of other types. See
[scoped batches](docs/book/worker.md#scoped-batches-one-entity-type).

Keyed jobs use database UTC for due/retry selection, retry deadlines and `sent_at`. NULL-token legacy
jobs retain local database `NOW()` and PHP-local retry calculation. The worker supports pre-binding
legacy tables and does not mutate the session timezone. [Clock and failure details](docs/book/worker.md).

![Queue acceptance and delivery architecture](docs/assets/architecture-diagram.svg)

## Development verification

```bash
composer validate --strict
composer test
composer analyse -- --memory-limit=512M
composer check:docs
composer check:examples
composer check:artifact
```

Without DB configuration, real-DB tests skip. CI is configured for PHP 8.2/8.3/8.4/8.5 with required MySQL
integration tests and an additional no-DB skip check. For a disposable dedicated database ending in
`_test`, set `EMAIL_DELIVERY_IT_DSN`, `EMAIL_DELIVERY_IT_USER`, `EMAIL_DELIVERY_IT_PASS` and
`EMAIL_DELIVERY_IT_REQUIRED=1`. Tests own/drop their queue tables; never target an application database.
See the [release checklist](docs/release-preparation.md) for evidence and documentation checks.

## License

This library is licensed under the [MIT License](LICENSE). Vulnerability reports follow [SECURITY.md](SECURITY.md).

## Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
