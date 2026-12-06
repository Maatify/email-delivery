<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

use function Maatify\EmailDelivery\ReleaseTools\requiredFiles;
use function Maatify\EmailDelivery\ReleaseTools\verifyIdentity;
use function Maatify\EmailDelivery\ReleaseTools\verifyFrozenReport;
use function Maatify\EmailDelivery\ReleaseTools\verifyInstalledMetadata;
use function Maatify\EmailDelivery\ReleaseTools\verifyZip;

require_once dirname(__DIR__, 2) . '/scripts/release/lib.php';

final class ReleaseArtifactVerificationTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/email7-verifier-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
        $root = dirname(__DIR__, 2);
        foreach (requiredFiles($root) as $path) {
            $parent = dirname($this->directory . '/' . $path);
            if (!is_dir($parent)) {
                self::assertTrue(mkdir($parent, 0700, true));
            }
            if (!copy($root . '/' . $path, $this->directory . '/' . $path)) {
                throw new RuntimeException('Cannot copy owned verifier fixture.');
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '') {
            return;
        }
        self::assertMatchesRegularExpression('~\A' . preg_quote(sys_get_temp_dir(), '~') . '/email7-verifier-[a-f0-9]{12}\z~', $this->directory);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testPreparedSourceAndCompleteArchivePassAsPositiveControls(): void
    {
        verifyIdentity($this->directory, '1.4.0');
        $required = requiredFiles($this->directory);
        $path = $this->archive();
        self::assertCount(count($required), verifyZip($path, $this->directory, $required));
    }

    public function testPublishedTargetAllowsFutureUnreleasedChanges(): void
    {
        $file = $this->directory . '/CHANGELOG.md';
        $content = (string) file_get_contents($file);
        self::assertStringContainsString("## [Unreleased]\n", $content);
        self::assertStringContainsString('## [1.4.0] - 2026-12-05', $content, 'The source must be in the published state.');
        file_put_contents($file, str_replace("## [Unreleased]\n", "## [Unreleased]\n\n### Added\n- Prepare the next release.\n", $content));
        verifyIdentity($this->directory, '1.4.0');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function staleIdentity(): iterable
    {
        yield 'version' => ['VERSION', '1.4.0', '1.3.0'];
        yield 'artifact identity' => ['README.md', 'Release artifact target: **1.4.0**', 'Release artifact target: **1.3.0**'];
        yield 'install target' => ['README.md', 'composer require maatify/email-delivery:1.4.0', 'composer require maatify/email-delivery:1.3.0'];
        yield 'changelog allocation' => ['CHANGELOG.md', '## [1.4.0]', '## [Unreleased legacy allocation]'];
        yield 'published compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.3.0...HEAD'];
        yield 'false release link' => ['CHANGELOG.md', '## [1.4.0]', "## [1.4.0]\n\nhttps://github.com/Maatify/email-delivery/releases/tag/v1.4.0"];
        yield 'security identity' => ['SECURITY.md', '**1.4.0**', '**1.3.0**'];
        yield 'target metadata' => ['release-target.json', '"target": "1.4.0"', '"target": "1.3.0"'];
        yield 'qualification state metadata' => ['release-target.json', '"publication_state_at_qualification": "unpublished"', '"publication_state_at_qualification": "published"'];
    }

    #[DataProvider('staleIdentity')]
    public function testPreviousVersionOrAllocationCannotQualify(string $path, string $before, string $after): void
    {
        $content = file_get_contents($this->directory . '/' . $path);
        self::assertIsString($content);
        self::assertStringContainsString($before, $content, 'Mutation must hit the actual candidate content.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.0');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unqualifiedPublicationClaims(): iterable
    {
        yield 'README latest release' => ['README.md', 'latest externally published version **at qualification**', 'latest externally published version currently'];
        yield 'security latest release' => ['SECURITY.md', 'At qualification, version **1.3.0** was the latest **published**', 'Version **1.3.0** is the latest **published**'];
        yield 'release notes status' => ['docs/releases/1.4.0-notes.md', 'at qualification, target 1.4.0 was **unpublished**', 'target 1.4.0 is **unpublished**'];
        yield 'prepared source claim, target' => ['examples/README.md', 'target 1.4.0. Worker reconnect', 'follow the prepared 1.4.0 source. Worker reconnect'];
        yield 'prepared source claim, previous version' => ['examples/README.md', 'target 1.4.0. Worker reconnect', 'follow the prepared 1.3.0 source. Worker reconnect'];
        yield 'prepared source claim, older version' => ['examples/README.md', 'target 1.4.0. Worker reconnect', 'follow the prepared 1.2.0 source. Worker reconnect'];
        yield 'example source publication claim, target' => ['examples/worker-runner.php', 'This example follows 1.4.0,', 'This example follows the unpublished 1.4.0 candidate,'];
        yield 'example source publication claim, previous version' => ['examples/worker-runner.php', 'This example follows 1.4.0,', 'This example follows the unpublished 1.3.0 candidate,'];
        yield 'SVG candidate label, target' => ['docs/assets/architecture-diagram.svg', 'Releases since 1.3.0 reclaim expired processing leases.', '1.4.0 candidate reclaims expired leases.'];
        yield 'SVG candidate label, previous version' => ['docs/assets/architecture-diagram.svg', 'Releases since 1.3.0 reclaim expired processing leases.', '1.3.0 candidate reclaims expired leases.'];
    }

    #[DataProvider('unqualifiedPublicationClaims')]
    public function testUnqualifiedMutablePublicationClaimsCannotQualify(string $path, string $before, string $after): void
    {
        $file = $this->directory . '/' . $path;
        $content = (string) file_get_contents($file);
        self::assertStringContainsString($before, $content, 'Mutation must hit the actual qualification snapshot.');
        file_put_contents($file, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.0');
    }

    public function testQualifiedHistoricalCandidateWordingForAnyVersionStillPasses(): void
    {
        $file = $this->directory . '/examples/README.md';
        $content = (string) file_get_contents($file);
        file_put_contents($file, $content
            . "\nAt the time of this maintainer preparation review, the 1.3.0 candidate was unpublished.\n"
            . "At qualification, the prepared 1.2.0 source was unpublished.\n");
        verifyIdentity($this->directory, '1.4.0');
        $this->addToAssertionCount(1);
    }

    public function testHistoricalAndCurrentPublicationClaimsInOneSentenceCannotShareQualifier(): void
    {
        $file = $this->directory . '/README.md';
        $content = (string) file_get_contents($file);
        file_put_contents($file, $content . "\nAt qualification, 1.3.0 was latest published, and the current publication state is published.\n");
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.0');
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function unsafeArchives(): iterable
    {
        yield 'missing guide' => ['docs/guides/USAGE_GUIDE.md', null];
        yield 'missing llms' => ['llms.txt', null];
        yield 'wrong source bytes' => ['README.md', 'wrong artifact'];
        yield 'environment file' => ['.env.fixture', 'not-a-real-secret'];
        yield 'development data' => ['.idea/project.xml', 'fixture'];
        yield 'assistant worktree data' => ['.claude/worktrees/fixture/.git', 'fixture'];
        yield 'parent traversal' => ['../escape.txt', 'fixture'];
    }

    #[DataProvider('unsafeArchives')]
    public function testActualArchiveCannotLoseRequiredFilesOrContainUnsafeEntries(string $path, ?string $bytes): void
    {
        $archive = $this->archive();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        if ($bytes === null) {
            self::assertTrue($zip->deleteName($path));
        } else {
            self::assertTrue($zip->addFromString($path, $bytes));
        }
        $zip->close();
        $this->expectException(RuntimeException::class);
        verifyZip($archive, $this->directory, requiredFiles($this->directory));
    }

    private function archive(): string
    {
        $archive = $this->directory . '/candidate.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive, ZipArchive::CREATE));
        foreach (requiredFiles($this->directory) as $path) {
            if (!$zip->addFile($this->directory . '/' . $path, $path)) {
                throw new RuntimeException('Cannot add owned fixture file.');
            }
        }
        $zip->close();
        return $archive;
    }

    public function testSymlinkArchiveMetadataIsRejectedBeforeExtraction(): void
    {
        $archive = $this->archive();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        self::assertTrue($zip->setExternalAttributesName('README.md', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        $zip->close();
        $this->expectException(RuntimeException::class);
        verifyZip($archive, $this->directory, requiredFiles($this->directory));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function badInstallations(): iterable
    {
        yield 'source fallback' => ['installation-source', 'source'];
        yield 'wrong version' => ['version', '1.1.1'];
        yield 'missing dist ref' => ['dist', ['type' => 'zip', 'url' => 'https://example.invalid/fixture']];
        yield 'wrong dist ref' => ['dist', ['type' => 'zip', 'url' => 'https://example.invalid/fixture', 'reference' => str_repeat('b', 40)]];
        yield 'wrong source ref' => ['source', ['reference' => str_repeat('b', 40)]];
    }

    #[DataProvider('badInstallations')]
    public function testPostPublicationEvidenceRejectsSourceFallbackAndIdentityMismatch(string $field, mixed $value): void
    {
        $valid = ['name' => 'maatify/email-delivery', 'version' => 'v1.3.0', 'installation-source' => 'dist',
            'dist' => ['type' => 'zip', 'url' => 'https://example.invalid/fixture', 'reference' => str_repeat('a', 40)],
            'source' => ['reference' => str_repeat('a', 40)]];
        self::assertSame($valid, verifyInstalledMetadata(['packages' => [$valid]], '1.3.0', str_repeat('a', 40)));
        $valid[$field] = $value;
        $this->expectException(RuntimeException::class);
        verifyInstalledMetadata(['packages' => [$valid]], '1.3.0', str_repeat('a', 40));
    }

    public function testActualPreparedCandidateIdentityIsValid(): void
    {
        verifyIdentity(dirname(__DIR__, 2), '1.4.0');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFrozenEvidence(): iterable
    {
        yield 'later live SHA' => ['candidate_sha', str_repeat('b', 40)];
        yield 'wrong version' => ['target', '1.4.1'];
        yield 'rehearsal' => ['mode', 'dirty-worktree-rehearsal'];
        yield 'missing archive check' => ['git_archive_verified', false];
        yield 'failed production autoload' => ['archive_production_autoload', 'FAIL'];
    }

    #[DataProvider('invalidFrozenEvidence')]
    public function testLiveReconciliationCannotReplaceQualifiedReleaseEvidence(string $field, mixed $value): void
    {
        $report = ['target' => '1.4.0', 'candidate_sha' => str_repeat('a', 40), 'outcome' => 'PASS',
            'mode' => 'committed-candidate', 'git_archive_verified' => true, 'archive_production_autoload' => 'PASS'];
        verifyFrozenReport($report, '1.4.0', str_repeat('a', 40));
        $report[$field] = $value;
        $this->expectException(RuntimeException::class);
        verifyFrozenReport($report, '1.4.0', str_repeat('a', 40));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidPublishedIdentity(): iterable
    {
        yield 'unknown state' => ['release-target.json', '"publication_state_in_this_snapshot": "published"', '"publication_state_in_this_snapshot": "unknown"', 'Unknown publication state'];
        yield 'invalid actual date' => ['release-target.json', '2026-12-05T23:35:32Z', '2026-02-31T23:35:32Z', 'Invalid actual publication timestamp'];
        yield 'missing publication evidence' => ['release-target.json', 'publication-verification.json', 'missing-evidence.json', 'Exact external publication evidence is required'];
        yield 'stale changelog date' => ['CHANGELOG.md', '## [1.4.0] - 2026-12-05', '## [1.4.0] - 2026-12-04', 'exactly one release heading with the actual publication date'];
        yield 'changelog heading with a second date' => ['CHANGELOG.md', '## [1.4.0] - 2026-12-05', '## [1.4.0] - 2026-12-05 - 2026-11-23', 'exactly one release heading with the actual publication date'];
        yield 'second changelog heading for the release' => ['CHANGELOG.md', "## [Unreleased]\n", "## [Unreleased]\n\n## [1.4.0] - 2026-11-23\n", 'exactly one release heading with the actual publication date'];
        yield 'missing release link' => ['CHANGELOG.md', '[1.4.0]: https://github.com/Maatify/email-delivery/releases/tag/v1.4.0', '[1.4.0]: https://example.invalid', 'Live release link is missing'];
        yield 'stale published compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.3.0...HEAD', 'Unreleased comparison must use the target tag'];
        yield 'stale latest published README baseline' => ['README.md', '1.4.0 became the latest published release', '1.3.0 became the latest published release', 'Live README publication date/availability paragraph'];
        yield 'stale README publication date' => ['README.md', 'published 2026-12-05 UTC).', 'published 2026-12-04 UTC).', 'Live README publication date/availability paragraph'];
        yield 'second README publication paragraph with another date' => ['README.md', 'At publication update on 2026-12-05, 1.4.0 became', "At publication update on 2026-11-23, 1.4.0 became the latest published release (published 2026-11-23 UTC).\nAt publication update on 2026-12-05, 1.4.0 became", 'Live README must carry exactly one publication update statement'];
        yield 'second README publication paragraph, same date, another version' => ['README.md', 'At publication update on 2026-12-05, 1.4.0 became', "At publication update on 2026-12-05, 1.3.0 became the latest published release (published 2026-12-05 UTC).\nAt publication update on 2026-12-05, 1.4.0 became", 'Live README must carry exactly one publication update statement'];
        yield 'stale latest published security baseline' => ['SECURITY.md', 'latest published version within the supported 1.x line is **1.4.0**.', 'latest published version within the supported 1.x line is **1.3.0**.', 'Live security policy must identify the latest published version'];
        yield 'second security publication paragraph with another date' => ['SECURITY.md', 'At publication update on 2026-12-05, the latest', "At publication update on 2026-11-23, the latest published version within the supported 1.x line is **1.4.0**.\nAt publication update on 2026-12-05, the latest", 'Live SECURITY must carry exactly one publication update statement'];
        yield 'second security publication paragraph, same date, another version' => ['SECURITY.md', 'At publication update on 2026-12-05, the latest', "At publication update on 2026-12-05, the latest published version within the supported 1.x line is **1.3.0**.\nAt publication update on 2026-12-05, the latest", 'Live SECURITY must carry exactly one publication update statement'];
    }

    /** The checked-in source is the live published one: the positive control passes it, each row corrupts one real fact. */
    #[DataProvider('invalidPublishedIdentity')]
    public function testPublishedLiveFactsMustMatchEvidenceAndActualDate(string $path, string $before, string $after, string $message): void
    {
        verifyIdentity($this->directory, '1.4.0');
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Published mutation must hit the real field.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        verifyIdentity($this->directory, '1.4.0');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function staleCurrentReleaseClaims(): iterable
    {
        yield 'usage guide' => ['docs/guides/USAGE_GUIDE.md', 'describes the released 1.4.0 package', 'describes the released 1.3.0 package'];
        yield 'usage guide, published wording' => ['docs/guides/USAGE_GUIDE.md', 'describes the released 1.4.0 package', 'describes the published 1.3.0 package'];
        yield 'worker book chapter' => ['docs/book/worker.md', 'describes the released 1.4.0 worker', 'describes the released 1.3.0 worker'];
        yield 'architecture chapter' => ['docs/book/architecture.md', 'current architecture of the released 1.4.0 package', 'current architecture of the released 1.3.0 package'];
        yield 'package reference' => ['docs/reference/PACKAGE_REFERENCE.md', 'It describes the released **1.4.0** contract', 'It describes the released **1.3.0** contract'];
        yield 'documentation map' => ['docs/README.md', 'This documentation describes the [1.4.0 release]', 'This documentation describes the [1.3.0 release]'];
        yield 'keyed reference' => ['docs/reference/idempotency.md', "remains part of the current\n[1.4.0 release]", "remains part of the current\n[1.3.0 release]"];
        yield 'examples index' => ['examples/README.md', 'These examples target 1.4.0.', 'These examples target 1.3.0.'];
        yield 'example source' => ['examples/worker-runner.php', 'This example follows 1.4.0,', 'This example follows 1.3.0,'];
        yield 'archived guide named first, own claim stale' => ['docs/guides/USAGE_GUIDE.md', 'This guide describes the released 1.4.0 package', 'For 1.3.0 consumers, the archived guide describes the released 1.3.0 package. This guide describes the released 1.3.0 package'];
    }

    #[DataProvider('staleCurrentReleaseClaims')]
    public function testPublishedSourceCannotPresentAnEarlierReleaseAsTheCurrentOne(string $path, string $before, string $after): void
    {
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Mutation must hit the real current-release claim.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stale current-release claim in ' . $path);
        verifyIdentity($this->directory, '1.4.0');
    }

    /** @return iterable<string, array{string}> */
    public static function currentReleaseRecords(): iterable
    {
        yield 'current release notes' => ['docs/releases/1.4.0-notes.md'];
        yield 'current publication record' => ['docs/releases/1.4.0-publication.md'];
    }

    #[DataProvider('currentReleaseRecords')]
    public function testTheCurrentReleaseNotesAndPublicationRecordAreInspectedLikeAnyOtherPage(string $path): void
    {
        $file = $this->directory . '/' . $path;
        file_put_contents($file, (string) file_get_contents($file) . "\nThis guide describes the released 1.3.0 package.\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stale current-release claim in ' . $path);
        verifyIdentity($this->directory, '1.4.0');
    }

    public function testGenuineHistoryAboutEarlierReleasesIsNotACurrentReleaseClaim(): void
    {
        $file = $this->directory . '/docs/guides/USAGE_GUIDE.md';
        file_put_contents($file, (string) file_get_contents($file)
            . "\nFor 1.3.0 consumers, the archived guide describes the released 1.3.0 package. The 1.2.0 documentation targets 1.2.0."
            . " This guide describes the released 1.4.0 package.\n");
        verifyIdentity($this->directory, '1.4.0');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function historicalRecords(): iterable
    {
        yield 'changelog' => ['CHANGELOG.md'];
        yield 'earlier release notes' => ['docs/releases/1.3.0-notes.md'];
        yield 'earlier publication record' => ['docs/releases/1.3.0-publication.md'];
        yield 'earlier preparation review' => ['docs/releases/1.3.0-review.md'];
        yield 'current preparation review snapshot' => ['docs/releases/1.4.0-review.md'];
    }

    #[DataProvider('historicalRecords')]
    public function testHistoricalRecordsKeepTheirOwnTimeFrame(string $path): void
    {
        $file = $this->directory . '/' . $path;
        file_put_contents($file, (string) file_get_contents($file) . "\nThis guide describes the released 1.3.0 package.\n");
        verifyIdentity($this->directory, '1.4.0');
        $this->addToAssertionCount(1);
    }

    public function testUnpublishedCandidateStateStillPassesAsPositiveControl(): void
    {
        $this->makeCandidateFixture();
        foreach (['README.md', 'SECURITY.md'] as $path) {
            self::assertStringNotContainsString('At publication update', (string) file_get_contents($this->directory . '/' . $path), 'A candidate carries no live publication paragraph.');
        }
        self::assertStringNotContainsString('The exact 1.4.0 version is available from Packagist', (string) file_get_contents($this->directory . '/README.md'));
        verifyIdentity($this->directory, '1.4.0');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function candidateStateViolations(): iterable
    {
        yield 'unallocated changes' => ['CHANGELOG.md', '## [Unreleased]', "## [Unreleased]\n\n### Added\nAllocated change left behind."];
        yield 'unpublished compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.3.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD'];
        yield 'false release link' => ['CHANGELOG.md', '## [1.4.0]', "## [1.4.0]\n\nhttps://github.com/Maatify/email-delivery/releases/tag/v1.4.0"];
    }

    #[DataProvider('candidateStateViolations')]
    public function testUnpublishedCandidateStateRejectsUnallocatedChangesAndFalseLinks(string $path, string $before, string $after): void
    {
        $this->makeCandidateFixture();
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Candidate mutation must hit the real field.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.0');
    }

    /**
     * Rewinds the four identity files (release-target.json, README.md, SECURITY.md, CHANGELOG.md) to the state they had
     * at the qualified commit, so the unpublished path stays covered. Each replacement must hit live text, and no live
     * publication claim survives: only the qualification snapshot remains.
     */
    private function makeCandidateFixture(): void
    {
        $targetPath = $this->directory . '/release-target.json';
        $target = json_decode((string) file_get_contents($targetPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($target);
        self::assertSame('published', $target['publication_state_in_this_snapshot'] ?? null, 'The source must be in the published state.');
        $target['publication_state_in_this_snapshot'] = 'unpublished';
        unset($target['published_at'], $target['qualified_sha'], $target['publication_evidence_url']);
        file_put_contents($targetPath, json_encode($target, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        foreach (self::prePublicationWording() as $path => $replacements) {
            $content = (string) file_get_contents($this->directory . '/' . $path);
            foreach ($replacements as [$live, $candidate]) {
                self::assertStringContainsString($live, $content, 'The source must be in the published state: ' . $path);
                $content = str_replace($live, $candidate, $content);
            }
            file_put_contents($this->directory . '/' . $path, $content);
        }

        // A candidate has allocated every change to its version: whatever the live file carries under Unreleased
        // after publication (later fixes awaiting a release) is not part of the candidate state.
        $changelogPath = $this->directory . '/CHANGELOG.md';
        $changelog = preg_replace('/^(## \[Unreleased\]\n)\n*.*?(?=^<a id=|^## \[)/ms', "$1\n", (string) file_get_contents($changelogPath), 1);
        self::assertIsString($changelog);
        file_put_contents($changelogPath, $changelog);
    }

    /** @return array<string, list<array{string, string}>> live wording => the wording before publication */
    private static function prePublicationWording(): array
    {
        $release = 'https://github.com/Maatify/email-delivery/releases/tag/v1.4.0';
        return [
            'README.md' => [
                ["At publication update on 2026-12-05, 1.4.0 became the latest published release (published 2026-12-05 UTC).\n"
                    . "Its release-qualified source is `72934953316cb64d2494a90a7b7225ad617124ac`; see the [publication record](docs/releases/1.4.0-publication.md)\n"
                    . "for CI, release-artifact and external Composer verification evidence.\n\n", ''],
                ["[publication record](docs/releases/1.3.0-publication.md)). These facts preserve the historical qualification snapshot.\n",
                    "[publication record](docs/releases/1.3.0-publication.md)). These publication facts are a qualification snapshot;\nthey do not assert the package's availability after qualification.\n"],
                ["mailbox arrival. Since 1.3.0 (and in 1.4.0), a job whose worker was interrupted after\n", "mailbox arrival. In 1.3.0, a job whose worker was interrupted after\n"],
                ["The exact 1.4.0 version is available from Packagist. Historical qualification instructions: At qualification, install\n"
                    . "`composer require maatify/email-delivery:1.3.0` until 1.4.0 was published; the command above supersedes it.\n"
                    . 'The unpinned command `composer', "Run that exact install command when 1.4.0 is available from Packagist. At qualification, install\n"
                    . "`composer require maatify/email-delivery:1.3.0`. The unpinned command\n`composer"],
            ],
            'SECURITY.md' => [
                ["At publication update on 2026-12-05, the latest published version within the supported 1.x line is **1.4.0**.\n"
                    . "It was published on 2026-12-05 from `72934953316cb64d2494a90a7b7225ad617124ac`; see the\n"
                    . "[publication record](docs/releases/1.4.0-publication.md).\n\n", ''],
                ['At qualification, the active security-supported major line was 1.x; the supported line remains 1.x.', 'At qualification, the active security-supported major line was 1.x.'],
            ],
            'CHANGELOG.md' => [
                ["[Semantic Versioning](https://semver.org/spec/v2.0.0.html). Published dates below use the corresponding\n"
                    . "GitHub Release publication date in UTC. The latest release is [1.4.0](docs/releases/1.4.0-publication.md);\n"
                    . "see [release preparation](docs/release-preparation.md) for qualification and publication procedures.\n",
                    "[Semantic Versioning](https://semver.org/spec/v2.0.0.html). This file's Unreleased section does not\n"
                    . "publish a version. See [release preparation](docs/release-preparation.md).\n"
                    . "Published dates below use the corresponding GitHub Release publication date in UTC.\n"],
                ['## [1.4.0] - 2026-12-05', '## [1.4.0]'],
                ['[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.3.0...HEAD'],
                ['[1.4.0]: ' . $release . "\n", ''],
            ],
        ];
    }

}
