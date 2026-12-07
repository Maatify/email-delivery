# Architecture

[Book](README.md) · [Keyed contract](../reference/idempotency.md) · [v1.4.0 publication record](../releases/1.4.0-publication.md)

This is the current architecture of version 1.4.1. The queue and worker behavior is unchanged
since 1.3.0 (published 2026-11-23) apart from the `last_error` clearing described in the
[queue chapter](queue.md); earlier 1.2.0 behavior is identified where relevant.

The package owns email delivery storage, rendering and transport. Applications own intent, identities,
authorization, connection/key configuration, process supervision and any HTTP integration.

![Architecture](../assets/architecture-diagram.svg)

| Component | Implemented responsibility |
| --- | --- |
| `PdoEmailQueueWriter` | Encrypt and insert one job per call; legacy void API |
| `PdoIdempotentEmailQueue` | Atomically bind explicit scoped identity to one job/receipt; reject content conflict |
| `PdoSyntheticEmailStore` | Independent encrypted inert recording and bounded expiry cleanup; no worker handoff |
| `cd_email_queue` | Encrypted recipient/context plus scheduling and processing metadata |
| `cd_email_enqueue_receipts` | Durable identity, encrypted digest and original job/receipt link |
| `EmailQueueWorker` | Claim due pending rows and the expired processing leases introduced in 1.3.0; commit, decrypt/render, invoke transport, record outcome/retry |
| `TwigEmailRenderer` | Nonempty subject block and HTML body; no plain-text body generation |
| `SmtpEmailTransport` | PHPMailer SMTP call with configured TLS/SSL behavior and optional Reply-To |

![Acceptance versus processing flow](../assets/email-flow-diagram.svg)

The worker lease/recovery behavior in this chapter was introduced in 1.3.0;
1.2.0 does not reclaim interrupted `processing` rows automatically. The keyed acceptance
transaction contains no SMTP call. Worker row locks protect batch claiming, not
the external side effect. A crash after claim leaves `processing` until the row's lease expires and a
later batch claims it again; a transport acceptance followed by lost acknowledgement can be ambiguous.
Delivery is at-least-once, not exactly-once SMTP. See [worker](worker.md) and [retry limits](retry-mechanism.md).

[ADR-008](../ADR-008-Email-Delivery-Independent-Queue.md) is the historical locked independent-channel
decision. [ADR-010](../ADR-010-Idempotent-Email-Enqueue.md) describes the keyed storage extension published in 1.2.0; it does not move notification orchestration into this library.

Synthetic storage is a separate optional path, outside both delivery-flow diagrams above. See
[ADR-011](../ADR-011-Synthetic-Email-Recording.md) and the [contract](../reference/synthetic-recording.md).
