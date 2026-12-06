# Queue storage and acceptance

[Book](README.md) · [Keyed API reference](../reference/idempotency.md) · [Install/upgrade](../upgrade.md)

This chapter describes the version 1.4.1 worker, whose queue behavior is unchanged since 1.3.0 apart from the `last_error` clearing described below.
[1.2.0](../releases/1.2.0-publication.md) does not reclaim interrupted `processing` jobs through a lease.

`cd_email_queue` stores encrypted recipient and template payload, their IV/tag/key IDs, plaintext
routing/template metadata, priority, due/retry timestamps, attempts and state. It stores template
context, **not pre-rendered HTML**. Rendering happens later in the worker.

| Path | Identity and transaction behavior |
| --- | --- |
| Legacy `PdoEmailQueueWriter::enqueue()` | Inserts each call, returns void, no idempotency key/receipt; does not own a transaction |
| Keyed `PdoIdempotentEmailQueue::enqueueOnce()` | Scoped explicit key, detached logical snapshot, atomic job/receipt, owned transaction |
| Scoped `find()` | Observes acceptance/current queue state without returning/decrypting recipient/context |

The [reference](../reference/idempotency.md) is the source for exact request fields, canonicalization,
validation, exception handling and retention rules. Do not infer a keyed receipt for a legacy job.

Keyed jobs carry immutable `enqueue_receipt_id`; legacy inserts leave it NULL. The token plus numeric
job ID prevents false association after purge/ID reuse. Receipts survive queue deletion and return
`queue_missing`; replay never recreates the purged job. There is no automatic receipt expiry/pruner.

Keyed schedule/timestamps are UTC. Legacy schedules retain their previous wall-clock behavior.
The worker's [per-row clock table](worker.md#clock-domains) explains mixed-table processing.
Lower numeric priority sorts first, then ID; a batch limit bounds selection, not external delivery time.

Since 1.3.0, the worker selects `pending` jobs whose schedule and optional retry deadline are due,
and `processing` jobs whose [processing lease](worker.md#processing-lease) has expired. Its state transition and
operational failure boundaries are documented in [worker](worker.md); a receipt is not an SMTP delivery
receipt or a mechanism to revive `processing` jobs.

From 1.4.1, `last_error` holds the last error stored for the job; earlier releases leave the previous error text on a job that later sent. It can still hold a prior error while the job is
`pending` (retrying), `processing` or `failed`, until the job settles; a fresh standalone row may hold `NULL`. The
updated worker writes an empty string in the same UPDATE that sets `status = 'sent'`, so it is cleared only when
that UPDATE takes effect (after a lost acknowledgement the worker cannot tell whether it did); `attempts` is left unchanged. There is no automatic backfill of previously `sent` rows (no schema
migration). Errors are also emitted through the worker's logger, which does not guarantee log retention.


## Separate inert storage

`PdoSyntheticEmailStore` appends encrypted data to optional `cd_email_synthetic_requests`, never
`cd_email_queue` or real receipts. Its result has no job/status, and its requested schedule is metadata.
Only explicit synthetic maintenance deletes its expired records, in bounded batches; the worker is
unchanged. See [synthetic contract](../reference/synthetic-recording.md) for retention and failure semantics.
