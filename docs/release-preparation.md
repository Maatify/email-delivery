# Release 1.4.1 preparation and verification

[Documentation](README.md) · [Package Reference](reference/PACKAGE_REFERENCE.md) · [1.4.1 changelog](../CHANGELOG.md#141) · [1.4.0 changelog](../CHANGELOG.md#140)

Version 1.4.1 is the Stable 1.x patch release published on 2026-12-07. Its immutable tag and [publication record](releases/1.4.1-publication.md)
contain the qualified SHA and publication evidence. At qualification, target 1.4.1 was unpublished. At qualification, the latest published release was 1.4.0
(published on 2026-12-05). The 1.4.0 immutable tag and [publication record](releases/1.4.0-publication.md)
contain its own qualified SHA and publication evidence. The immutable 1.3.0 artifact and [publication record](releases/1.3.0-publication.md),
and the 1.2.0 artifact and [publication record](releases/1.2.0-publication.md), remain historical evidence. This guide retains the
preparation, qualification and verification procedures; it does not authorize a future tag, GitHub Release, Packagist
publication, or production migration.

## Candidate content

For a candidate, `release-target.json`, VERSION, README identity/install boundary, undated CHANGELOG allocation and
SECURITY lifecycle wording must identify the same target. For 1.4.1 the observed baseline at qualification was 1.4.0, and its
only runtime change was the worker's `last_error` fix (with its tests and documentation); it had no API, PHP requirement, dependency range or SQL
change. The source delta also holds release tooling (`scripts/release/lib.php` and its unit tests, changed by the 1.4.0 reconciliation
and by this candidate) and documentation, none of it installed runtime behavior. Review the [1.4.1 semantic review](releases/1.4.1-review.md) and [curated release notes](releases/1.4.1-notes.md).
For 1.4.0 the observed baseline at qualification was 1.3.0, and its
main changes were the PHPMailer `^7.4.1` security floor and the opt-in SMTP transport `hostname`, with the associated CI,
test and documentation work; it had no SQL change.
Review the [1.4.0 semantic review](releases/1.4.0-review.md), [curated release notes](releases/1.4.0-notes.md),
[schema adoption](upgrade.md), real receipt/key retention, legacy/keyed clocks, synthetic isolation/retention,
and delivery/retry limits. The 1.3.0 and 1.2.0 publication records and release notes remain unchanged. No production
SQL or SMTP is run by preparation tooling.

Version 1.4.0 facts must not be attributed to the installed 1.3.0 package. In particular, the PHPMailer `^7.4.1`
range and the `hostname` setting belong to 1.4.0 and later; published 1.3.0 accepts `^6.9 || ^7.0` and has no
`hostname`, and published 1.2.0 requires PHPMailer `^6.9`.

## Local commands and CI parity

Run from a Git checkout with development dependencies and PHP 8.2+; artifact commands also need Git,
Composer CLI and PHP zip. Contributor environment/setup rules are in [CONTRIBUTING](../CONTRIBUTING.md).

```bash
composer validate --strict
composer test
composer analyse -- --memory-limit=512M
composer check:docs
composer check:examples
composer check:artifact -- --allow-dirty
```

The dirty artifact command is a rehearsal only. A qualifying artifact run requires a clean committed
candidate and must use `composer check:artifact` without `--allow-dirty`.

Full Applicable CI runs PHP 8.2/8.3/8.4/8.5, required isolated MySQL integration, no-DB safe skips,
PHPStan including consumer examples/release scripts, documentation/API inventory, safe example smoke,
and syntax. For local SQL gates set an explicitly disposable `_test` DSN and
`EMAIL_DELIVERY_IT_REQUIRED=1`; tests own/drop their queue tables. The SMTP integration test requires
an isolated SMTP test service. Confirm MariaDB separately when claiming MariaDB compatibility. Without
the required services, skipped integration tests are not a full gate. Never use production credentials
or real SMTP.

`check:docs` checks local links/anchors, PHP snippets, SVG XML, llms navigation and actual public
signatures against the canonical reference. `check:examples` exercises safe rendering/in-memory ports;
DB/worker examples remain explicitly host-dependent functions and receive static/syntax validation.
Inspect the GitHub-rendered README/governance pages during review; syntax checks do not prove appearance.

`check:artifact` checks target identity/allocation/support boundaries, creates **actual Composer and Git
archives**, compares exported bytes and required consumer files, rejects development/environment content,
installs production dependencies from the extracted archive in an isolated Composer home/cache, and
smoke-checks public-type autoload without SMTP/SQL. Reports explicitly distinguish rehearsals from a
committed candidate. Set `EMAIL_RELEASE_EVIDENCE_DIR` to a new/empty absolute directory to choose evidence
storage; otherwise a new owned temporary directory is created. Evidence includes target, SHA/tree,
Composer version, file hashes, archives and logs; failures are nonzero and retain failure evidence when
initialized. The CI artifact job uploads selected reports/archives. Download important evidence to durable
owner-controlled storage before tag; CI retention is finite. Preserve semantic review and owner approval
alongside it.

## Qualification after approved integration

1. Keep all release preparation work on a topic branch and submit it through a PR. Do not commit
   release-preparation changes directly on `main`.
2. The owner reviews and merges the preparation PR; workflows do not create a tag or release.
3. Record the actual approved main commit as the release candidate SHA.
4. Require Full Applicable CI **and** Release Artifact Verification from the same workflow SHA. Both feed
   `CI Gate`; PR merge-ref/branch results do not qualify a later main commit.
5. Review semantic claims, current distribution state and retained evidence. Automated string/structure
   checks are supplemental, not independent proof that prose guarantees are true.
6. Only after both gates and review pass on that exact main SHA does it become release-qualified. Any later
   commit intended for the same release needs qualification again.
7. Obtain separate owner authorization for tag/release/publication and use exactly that SHA. Do not move
   an existing tag. Use curated release notes (for 1.4.1, [these](releases/1.4.1-notes.md); for 1.4.0, [these](releases/1.4.0-notes.md)), not a PR-body dump.

## Post-publication verification

After an independently authorized release becomes externally available, run the maintained local
command using its full release-qualified SHA. For 1.4.1, the exact command is:

```bash
composer verify:published -- --version=1.4.1 --sha=458e4e3f9d4d7e4153497776ee048ed328a100d0
```

For 1.4.1 it ran as the manual workflow ([run 47733123412](https://github.com/Maatify/email-delivery/actions/runs/47733123412)) with that version and SHA.
For 1.4.0, the exact command was `composer verify:published -- --version=1.4.0 --sha=72934953316cb64d2494a90a7b7225ad617124ac`.
For 1.3.0, it was `composer verify:published -- --version=1.3.0 --sha=f72addfaff7da1813e2b1005bf706713512e375b`.

Run the local command from a checkout of that exact qualified SHA, so it uses the tooling that release was qualified with. This is
what the manual workflow does. The identity check now also rejects a guide that names another release as the one it describes, so a
later checkout's tooling would reject an older release's frozen guides (the published 1.4.0 usage guide names 1.3.0); older tags are
not verified from a later checkout. Do not change an immutable release to satisfy it.

The equivalent manual workflow is `published-artifact.yml`; its inputs are the exact version and SHA.
It does not publish. The script creates a fresh external Composer project with controlled environment,
isolated home/cache and no custom/path repository, records effective configuration/Composer version,
requires the exact version from the default Packagist channel, and verifies **observed dist mode** in
installed metadata. It rejects source fallback and mismatched source/dist references, verifies identity,
and compares every installed file against an independent Git export of the qualified SHA. Extra/missing
files or bytes fail. No source-only delivery exception is selected for this package.

For 1.4.1, Published Artifact Verification **PASS**: Composer observed `dist` mode, source and dist
references matched the qualified SHA, PHPMailer resolved to 7.4.1, and 113 installed files matched an independent Git export byte for byte,
with Composer 2.11.3 and PHP 8.5.13. See the [publication record](releases/1.4.1-publication.md)
and attached [verification report](https://github.com/Maatify/email-delivery/releases/download/v1.4.1/publication-verification.json).
For 1.4.0 the same check passed with 110 installed files, Composer 2.10.2 and PHP 8.5.13; see its [publication record](releases/1.4.0-publication.md).
For 1.3.0 the same check passed with 104 installed files; see its [publication record](releases/1.3.0-publication.md).
A local archive install or runtime harness does not substitute for this external integrity evidence.

After publication, reconcile the **full live-document state** on a follow-up documentation change. For each release,
that reconciliation is submitted separately from the immutable release tag. Update the actual date, release link
and Unreleased compare base in `CHANGELOG.md`, and the `publication_state_in_this_snapshot`, `published_at`, `qualified_sha` and
`publication_evidence_url` fields in `release-target.json`; make `README.md` and `SECURITY.md` record the publication facts in live source. Preserve the
immutable qualification snapshot in the release artifact. Reconcile current-source wording and make the behavior
available-state accurate in `SECURITY_AUDIT.md`, `docs/README.md`,
`docs/ADR-013-PHPMailer-Security-Floor.md`, `docs/ADR-014-Transport-Host-Identity.md`,
`docs/book/transport.md`, `docs/how-to/configure-smtp.md`, `docs/reference/PACKAGE_REFERENCE.md`,
`docs/upgrade.md`, this guide and `docs/releases/1.4.0-notes.md`, and add a publication record. This list is what 1.4.0 needed, not
an exhaustive one: also search the whole tree, as that reconciliation did, for every page the publication made false. Convert the draft notes
to the published release notes. Keep `docs/releases/1.4.0-review.md` as a historical preparation snapshot. Re-run
documentation, example, CI and published-artifact verification after that reconciliation. In every state
(candidate, tag and published source) `check:artifact` also fails when a guide, chapter, example or the current release's own notes or
publication record says of itself that it describes, targets or follows a release other than the target. It is a narrow wording check, not a
semantic one: third-person history, the changelog, preparation review snapshots and the records of earlier releases are not
inspected. For 1.4.1 the reconciliation adds `docs/releases/1.4.1-publication.md` and converts its notes. The guides do not need to move: they already say
"describes version 1.4.1" (and the examples "target 1.4.1"), which names the target, makes no publication claim and stays true in the tag and
after publication. The 1.4.0 tag, by contrast, shipped guides that named 1.3.0 until its reconciliation. Do not
rewrite the immutable release artifact; any tracked correction to it needs a new version.
