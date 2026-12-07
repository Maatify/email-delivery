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
        verifyIdentity($this->directory, '1.4.1');
        $required = requiredFiles($this->directory);
        $path = $this->archive();
        self::assertCount(count($required), verifyZip($path, $this->directory, $required));
    }

    public function testPublishedTargetAllowsFutureUnreleasedChanges(): void
    {
        $this->assertPublishedSource();
        $file = $this->directory . '/CHANGELOG.md';
        $content = (string) file_get_contents($file);
        self::assertStringContainsString("## [Unreleased]\n", $content);
        self::assertStringContainsString('## [1.4.1] - 2026-12-07', $content, 'The source must be in the published state.');
        file_put_contents($file, str_replace("## [Unreleased]\n", "## [Unreleased]\n\n### Added\n- Prepare the next release.\n", $content));
        verifyIdentity($this->directory, '1.4.1');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function staleIdentity(): iterable
    {
        yield 'version' => ['VERSION', '1.4.1', '1.4.0'];
        yield 'artifact identity' => ['README.md', 'Release artifact target: **1.4.1**', 'Release artifact target: **1.4.0**'];
        yield 'install target' => ['README.md', 'composer require maatify/email-delivery:1.4.1', 'composer require maatify/email-delivery:1.4.0'];
        yield 'changelog allocation' => ['CHANGELOG.md', '## [1.4.1]', '## [Unreleased legacy allocation]'];
        yield 'stale compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.3.0...HEAD'];
        yield 'false release link' => ['CHANGELOG.md', '## [1.4.1]', "## [1.4.1]\n\nhttps://github.com/Maatify/email-delivery/releases/tag/v1.4.1"];
        yield 'security identity' => ['SECURITY.md', '**1.4.1**', '**1.4.0**'];
        yield 'target metadata' => ['release-target.json', '"target": "1.4.1"', '"target": "1.4.0"'];
        yield 'qualification state metadata' => ['release-target.json', '"publication_state_at_qualification": "unpublished"', '"publication_state_at_qualification": "published"'];
    }

    #[DataProvider('staleIdentity')]
    public function testPreviousVersionOrAllocationCannotQualify(string $path, string $before, string $after): void
    {
        $this->makeCandidateFixture();
        $content = file_get_contents($this->directory . '/' . $path);
        self::assertIsString($content);
        self::assertStringContainsString($before, $content, 'Mutation must hit the actual candidate content.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.1');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unqualifiedPublicationClaims(): iterable
    {
        yield 'README latest release' => ['README.md', 'latest externally published version **at qualification**', 'latest externally published version currently'];
        yield 'security latest release' => ['SECURITY.md', 'At qualification, version **1.4.0** was the latest **published**', 'Version **1.4.0** is the latest **published**'];
        yield 'release notes status' => ['docs/releases/1.4.1-notes.md', 'at qualification, target 1.4.1 was **unpublished**', 'target 1.4.1 is **unpublished**'];
        yield 'prepared source claim, target' => ['examples/README.md', 'target 1.4.1. Worker reconnect', 'follow the prepared 1.4.1 source. Worker reconnect'];
        yield 'prepared source claim, previous version' => ['examples/README.md', 'target 1.4.1. Worker reconnect', 'follow the prepared 1.4.0 source. Worker reconnect'];
        yield 'prepared source claim, older version' => ['examples/README.md', 'target 1.4.1. Worker reconnect', 'follow the prepared 1.2.0 source. Worker reconnect'];
        yield 'example source publication claim, target' => ['examples/worker-runner.php', 'This example follows 1.4.1;', 'This example follows the unpublished 1.4.1 candidate;'];
        yield 'example source publication claim, previous version' => ['examples/worker-runner.php', 'This example follows 1.4.1;', 'This example follows the unpublished 1.4.0 candidate;'];
        yield 'SVG candidate label, target' => ['docs/assets/architecture-diagram.svg', 'Releases since 1.3.0 reclaim expired processing leases.', '1.4.1 candidate reclaims expired leases.'];
        yield 'SVG candidate label, previous version' => ['docs/assets/architecture-diagram.svg', 'Releases since 1.3.0 reclaim expired processing leases.', '1.4.0 candidate reclaims expired leases.'];
    }

    #[DataProvider('unqualifiedPublicationClaims')]
    public function testUnqualifiedMutablePublicationClaimsCannotQualify(string $path, string $before, string $after): void
    {
        $this->makeCandidateFixture();
        $file = $this->directory . '/' . $path;
        $content = (string) file_get_contents($file);
        self::assertStringContainsString($before, $content, 'Mutation must hit the actual qualification snapshot.');
        file_put_contents($file, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.1');
    }

    public function testQualifiedHistoricalCandidateWordingForAnyVersionStillPasses(): void
    {
        $this->makeCandidateFixture();
        $file = $this->directory . '/examples/README.md';
        $content = (string) file_get_contents($file);
        file_put_contents($file, $content
            . "\nAt the time of this maintainer preparation review, the 1.4.0 candidate was unpublished.\n"
            . "At qualification, the prepared 1.2.0 source was unpublished.\n");
        verifyIdentity($this->directory, '1.4.1');
        $this->addToAssertionCount(1);
    }

    public function testHistoricalAndCurrentPublicationClaimsInOneSentenceCannotShareQualifier(): void
    {
        $this->makeCandidateFixture();
        $file = $this->directory . '/README.md';
        $content = (string) file_get_contents($file);
        file_put_contents($file, $content . "\nAt qualification, 1.4.0 was latest published, and the current publication state is published.\n");
        $this->expectException(RuntimeException::class);
        verifyIdentity($this->directory, '1.4.1');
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
        $valid = ['name' => 'maatify/email-delivery', 'version' => 'v1.4.0', 'installation-source' => 'dist',
            'dist' => ['type' => 'zip', 'url' => 'https://example.invalid/fixture', 'reference' => str_repeat('a', 40)],
            'source' => ['reference' => str_repeat('a', 40)]];
        self::assertSame($valid, verifyInstalledMetadata(['packages' => [$valid]], '1.4.0', str_repeat('a', 40)));
        $valid[$field] = $value;
        $this->expectException(RuntimeException::class);
        verifyInstalledMetadata(['packages' => [$valid]], '1.4.0', str_repeat('a', 40));
    }

    public function testActualLiveSourceIdentityIsValid(): void
    {
        verifyIdentity(dirname(__DIR__, 2), '1.4.1');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFrozenEvidence(): iterable
    {
        yield 'later live SHA' => ['candidate_sha', str_repeat('b', 40)];
        yield 'wrong version' => ['target', '1.4.2'];
        yield 'rehearsal' => ['mode', 'dirty-worktree-rehearsal'];
        yield 'missing archive check' => ['git_archive_verified', false];
        yield 'failed production autoload' => ['archive_production_autoload', 'FAIL'];
    }

    #[DataProvider('invalidFrozenEvidence')]
    public function testLiveReconciliationCannotReplaceQualifiedReleaseEvidence(string $field, mixed $value): void
    {
        $report = ['target' => '1.4.1', 'candidate_sha' => str_repeat('a', 40), 'outcome' => 'PASS',
            'mode' => 'committed-candidate', 'git_archive_verified' => true, 'archive_production_autoload' => 'PASS'];
        verifyFrozenReport($report, '1.4.1', str_repeat('a', 40));
        $report[$field] = $value;
        $this->expectException(RuntimeException::class);
        verifyFrozenReport($report, '1.4.1', str_repeat('a', 40));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidPublishedIdentity(): iterable
    {
        yield 'unknown state' => ['release-target.json', '"publication_state_in_this_snapshot": "published"', '"publication_state_in_this_snapshot": "unknown"', 'Unknown publication state'];
        yield 'invalid actual date' => ['release-target.json', '2026-12-07T02:04:15Z', '2026-02-31T02:04:15Z', 'Invalid actual publication timestamp'];
        yield 'missing publication evidence' => ['release-target.json', 'publication-verification.json', 'missing-evidence.json', 'Exact external publication evidence is required'];
        yield 'stale changelog date' => ['CHANGELOG.md', '## [1.4.1] - 2026-12-07', '## [1.4.1] - 2026-12-06', 'exactly one release heading with the actual publication date'];
        yield 'changelog heading with a second date' => ['CHANGELOG.md', '## [1.4.1] - 2026-12-07', '## [1.4.1] - 2026-12-07 - 2026-11-23', 'exactly one release heading with the actual publication date'];
        yield 'second changelog heading for the release' => ['CHANGELOG.md', "## [Unreleased]\n", "## [Unreleased]\n\n## [1.4.1] - 2026-11-23\n", 'exactly one release heading with the actual publication date'];
        yield 'missing release link' => ['CHANGELOG.md', '[1.4.1]: https://github.com/Maatify/email-delivery/releases/tag/v1.4.1', '[1.4.1]: https://example.invalid', 'Live release link is missing'];
        yield 'stale published compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.1...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', 'Unreleased comparison must use the target tag'];
        yield 'stale latest published README baseline' => ['README.md', '1.4.1 became the latest published release', '1.4.0 became the latest published release', 'Live README publication date/availability paragraph'];
        yield 'stale README publication date' => ['README.md', 'published 2026-12-07 UTC).', 'published 2026-12-06 UTC).', 'Live README publication date/availability paragraph'];
        yield 'second README publication paragraph with another date' => ['README.md', 'At publication update on 2026-12-07, 1.4.1 became', "At publication update on 2026-11-23, 1.4.1 became the latest published release (published 2026-11-23 UTC).\nAt publication update on 2026-12-07, 1.4.1 became", 'Live README must carry exactly one publication update statement'];
        yield 'second README publication paragraph, same date, another version' => ['README.md', 'At publication update on 2026-12-07, 1.4.1 became', "At publication update on 2026-12-07, 1.4.0 became the latest published release (published 2026-12-07 UTC).\nAt publication update on 2026-12-07, 1.4.1 became", 'Live README must carry exactly one publication update statement'];
        yield 'stale latest published security baseline' => ['SECURITY.md', 'latest published version within the supported 1.x line is **1.4.1**.', 'latest published version within the supported 1.x line is **1.4.0**.', 'Live security policy must identify the latest published version'];
        yield 'second security publication paragraph with another date' => ['SECURITY.md', 'At publication update on 2026-12-07, the latest', "At publication update on 2026-11-23, the latest published version within the supported 1.x line is **1.4.1**.\nAt publication update on 2026-12-07, the latest", 'Live SECURITY must carry exactly one publication update statement'];
        yield 'second security publication paragraph, same date, another version' => ['SECURITY.md', 'At publication update on 2026-12-07, the latest', "At publication update on 2026-12-07, the latest published version within the supported 1.x line is **1.4.0**.\nAt publication update on 2026-12-07, the latest", 'Live SECURITY must carry exactly one publication update statement'];
    }

    /** The fast-forwarded published state is the positive control; each row corrupts one real fact in it. */
    #[DataProvider('invalidPublishedIdentity')]
    public function testPublishedLiveFactsMustMatchEvidenceAndActualDate(string $path, string $before, string $after, string $message): void
    {
        $this->assertPublishedSource();
        verifyIdentity($this->directory, '1.4.1');
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Published mutation must hit the real field.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        verifyIdentity($this->directory, '1.4.1');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function staleCurrentReleaseClaims(): iterable
    {
        yield 'usage guide' => ['docs/guides/USAGE_GUIDE.md', 'describes version 1.4.1', 'describes version 1.4.0'];
        yield 'usage guide, released wording' => ['docs/guides/USAGE_GUIDE.md', 'describes version 1.4.1', 'describes the released 1.4.0 package'];
        yield 'usage guide, published wording' => ['docs/guides/USAGE_GUIDE.md', 'describes version 1.4.1', 'describes the published 1.4.0 package'];
        yield 'worker book chapter' => ['docs/book/worker.md', 'describes the version 1.4.1 worker', 'describes the version 1.4.0 worker'];
        yield 'queue chapter' => ['docs/book/queue.md', 'describes the version 1.4.1 worker', 'describes the version 1.4.0 worker'];
        yield 'introduction' => ['docs/book/introduction.md', 'describes version 1.4.1', 'describes version 1.4.0'];
        yield 'worker setup guide' => ['docs/how-to/setup-worker.md', 'describes version 1.4.1', 'describes version 1.4.0'];
        yield 'architecture chapter' => ['docs/book/architecture.md', 'current architecture of version 1.4.1', 'current architecture of version 1.4.0'];
        yield 'architecture chapter, released wording' => ['docs/book/architecture.md', 'current architecture of version 1.4.1', 'current architecture of the released 1.4.0'];
        yield 'package reference' => ['docs/reference/PACKAGE_REFERENCE.md', 'It describes the **1.4.1** contract', 'It describes the **1.4.0** contract'];
        yield 'documentation map' => ['docs/README.md', 'This documentation describes version [1.4.1]', 'This documentation describes version [1.4.0]'];
        yield 'keyed reference' => ['docs/reference/idempotency.md', "remains part of version\n[1.4.1]", "remains part of version\n[1.4.0]"];
        yield 'keyed reference, current wording' => ['docs/reference/idempotency.md', "remains part of version\n[1.4.1]", "remains part of the current\n[1.4.0 release]"];
        yield 'examples index' => ['examples/README.md', 'These examples target 1.4.1.', 'These examples target 1.4.0.'];
        yield 'example source' => ['examples/worker-runner.php', 'This example follows 1.4.1;', 'This example follows 1.4.0;'];
        yield 'archived guide named first, own claim stale' => ['docs/guides/USAGE_GUIDE.md', 'This guide describes version 1.4.1', 'For 1.4.0 consumers, the archived guide describes version 1.4.0. This guide describes version 1.4.0'];
    }

    #[DataProvider('staleCurrentReleaseClaims')]
    public function testCandidateCannotPresentAnEarlierReleaseAsTheOneItDescribes(string $path, string $before, string $after): void
    {
        $this->makeCandidateFixture();
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Mutation must hit the real claim in the candidate.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stale current-release claim in ' . $path);
        verifyIdentity($this->directory, '1.4.1');
    }

    #[DataProvider('staleCurrentReleaseClaims')]
    public function testPublishedSourceCannotPresentAnEarlierReleaseAsTheCurrentOne(string $path, string $before, string $after): void
    {
        $this->assertPublishedSource();
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Mutation must hit the real current-release claim.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stale current-release claim in ' . $path);
        verifyIdentity($this->directory, '1.4.1');
    }

    /** @return iterable<string, array{string, string, string}> a publication claim before publication, in version-scoped wording */
    public static function publicationClaimsInTheCandidateGuides(): iterable
    {
        yield 'usage guide, latest published' => ['docs/guides/USAGE_GUIDE.md', 'describes version 1.4.1', 'describes the latest published version 1.4.1'];
        yield 'worker book, currently published' => ['docs/book/worker.md', 'describes the version 1.4.1 worker', 'describes the currently published 1.4.1 worker'];
        yield 'keyed reference, current published' => ['docs/reference/idempotency.md', "remains part of version\n[1.4.1]", "remains part of the current published\n[1.4.1]"];
        yield 'keyed reference, current release' => ['docs/reference/idempotency.md', "remains part of version\n[1.4.1]", "remains part of the current 1.4.1 release,\nwhich is currently published,\n[1.4.1]"];
        yield 'examples index, unpublished candidate' => ['examples/README.md', 'These examples target 1.4.1.', 'These examples target the unpublished 1.4.1 candidate.'];
        yield 'example source, not yet published' => ['examples/worker-runner.php', 'This example follows 1.4.1;', 'This example follows 1.4.1, which is not yet published;'];
    }

    #[DataProvider('publicationClaimsInTheCandidateGuides')]
    public function testAnUnqualifiedPublicationClaimStillFailsInTheCandidateGuides(string $path, string $before, string $after): void
    {
        $this->makeCandidateFixture();
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Mutation must hit the real guide wording.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Publication-state claim must be qualified');
        verifyIdentity($this->directory, '1.4.1');
    }

    /** @return iterable<string, array{string}> */
    public static function currentReleaseRecords(): iterable
    {
        yield 'current release notes' => ['docs/releases/1.4.1-notes.md'];
        yield 'current publication record' => ['docs/releases/1.4.1-publication.md'];
    }

    #[DataProvider('currentReleaseRecords')]
    public function testTheCurrentReleaseNotesAndPublicationRecordAreInspectedLikeAnyOtherPage(string $path): void
    {
        $this->assertPublishedSource();
        $file = $this->directory . '/' . $path;
        file_put_contents($file, (string) file_get_contents($file) . "\nThis guide describes the released 1.4.0 package.\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stale current-release claim in ' . $path);
        verifyIdentity($this->directory, '1.4.1');
    }

    public function testGenuineHistoryAboutEarlierReleasesIsNotACurrentReleaseClaim(): void
    {
        $this->assertPublishedSource();
        $file = $this->directory . '/docs/guides/USAGE_GUIDE.md';
        file_put_contents($file, (string) file_get_contents($file)
            . "\nFor 1.4.0 consumers, the archived guide describes the released 1.4.0 package. The 1.2.0 documentation targets 1.2.0."
            . " This guide describes version 1.4.1.\n");
        verifyIdentity($this->directory, '1.4.1');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function historicalRecords(): iterable
    {
        yield 'changelog' => ['CHANGELOG.md'];
        yield 'earlier release notes' => ['docs/releases/1.4.0-notes.md'];
        yield 'earlier publication record' => ['docs/releases/1.4.0-publication.md'];
        yield 'earlier preparation review' => ['docs/releases/1.4.0-review.md'];
        yield 'current preparation review snapshot' => ['docs/releases/1.4.1-review.md'];
    }

    #[DataProvider('historicalRecords')]
    public function testHistoricalRecordsKeepTheirOwnTimeFrame(string $path): void
    {
        $this->assertPublishedSource();
        $file = $this->directory . '/' . $path;
        file_put_contents($file, (string) file_get_contents($file) . "\nThis guide describes the released 1.4.0 package.\n");
        verifyIdentity($this->directory, '1.4.1');
        $this->addToAssertionCount(1);
    }

    public function testUnpublishedCandidateStateStillPassesAsPositiveControl(): void
    {
        $this->makeCandidateFixture();
        foreach (['README.md', 'SECURITY.md'] as $path) {
            self::assertStringNotContainsString('At publication update', (string) file_get_contents($this->directory . '/' . $path), 'A candidate carries no live publication paragraph.');
        }
        self::assertStringNotContainsString('The exact 1.4.1 version is available from Packagist', (string) file_get_contents($this->directory . '/README.md'));
        foreach (requiredFiles($this->directory) as $path) {
            if (str_ends_with($path, '.md')) {
                self::assertDoesNotMatchRegularExpression('~\\]\\([^)]*1\\.4\\.1-publication\\.md~', (string) file_get_contents($this->directory . '/' . $path), 'A candidate links no publication record of its own: ' . $path);
            }
        }
        verifyIdentity($this->directory, '1.4.1');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function candidateStateViolations(): iterable
    {
        yield 'unallocated changes' => ['CHANGELOG.md', '## [Unreleased]', "## [Unreleased]\n\n### Added\nAllocated change left behind.", 'Allocated changes remain under Unreleased'];
        yield 'unpublished compare base' => ['CHANGELOG.md', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.1...HEAD', 'Unreleased comparison must use'];
        yield 'false release link' => ['CHANGELOG.md', '## [1.4.1]', "## [1.4.1]\n\nhttps://github.com/Maatify/email-delivery/releases/tag/v1.4.1", 'must not link to a nonexistent release'];
    }

    #[DataProvider('candidateStateViolations')]
    public function testUnpublishedCandidateStateRejectsUnallocatedChangesAndFalseLinks(string $path, string $before, string $after, string $message): void
    {
        $this->makeCandidateFixture();
        $content = (string) file_get_contents($this->directory . '/' . $path);
        self::assertStringContainsString($before, $content, 'Candidate mutation must hit the real field.');
        file_put_contents($this->directory . '/' . $path, str_replace($before, $after, $content));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        verifyIdentity($this->directory, '1.4.1');
    }

    public function testReconstructedCandidateIgnoresLaterUnreleasedEntriesOfThePublishedSource(): void
    {
        $file = $this->directory . '/CHANGELOG.md';
        $content = (string) file_get_contents($file);
        file_put_contents($file, str_replace("## [Unreleased]\n", "## [Unreleased]\n\n### Added\n- Prepare the next release.\n", $content));
        $this->makeCandidateFixture();
        self::assertStringNotContainsString('Prepare the next release', (string) file_get_contents($file));
        verifyIdentity($this->directory, '1.4.1');
        $this->addToAssertionCount(1);
    }

    private function assertPublishedSource(): void
    {
        $target = json_decode((string) file_get_contents($this->directory . '/release-target.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($target);
        self::assertSame('published', $target['publication_state_in_this_snapshot'] ?? null, 'The source must be in the published state.');
    }

    /**
     * Reconstructs the qualified, unpublished candidate from the published source: the identity files (release-target.json,
     * README.md, SECURITY.md, CHANGELOG.md), the documentation pages this reconciliation changed and the publication record are
     * rewound, and later entries under Unreleased are removed. Each replacement must hit live text, no live publication claim or
     * link to the removed record survives, and only the qualification snapshot remains.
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

        foreach ([...self::prePublicationWording(), ...self::candidateDocumentationWording()] as $path => $replacements) {
            $content = (string) file_get_contents($this->directory . '/' . $path);
            foreach ($replacements as [$live, $candidate]) {
                self::assertStringContainsString($live, $content, 'The source must be in the published state: ' . $path);
                $content = str_replace($live, $candidate, $content);
            }
            file_put_contents($this->directory . '/' . $path, $content);
        }
        self::assertTrue(unlink($this->directory . '/docs/releases/1.4.1-publication.md'));

        // A candidate has allocated every change to its version: whatever the live file carries under Unreleased
        // after publication (later fixes awaiting a release) is not part of the candidate state.
        $changelogPath = $this->directory . '/CHANGELOG.md';
        $changelog = preg_replace('/^(## \[Unreleased\]\n)\n*.*?(?=^<a id=|^## \[)/ms', "$1\n", (string) file_get_contents($changelogPath), 1);
        self::assertIsString($changelog);
        file_put_contents($changelogPath, $changelog);
    }

    /** @return array<string, list<array{string, string}>> the documentation pages this reconciliation changed => their wording in the qualified candidate */
    private static function candidateDocumentationWording(): array
    {
        return [
            'docs/README.md' => [
                ['This documentation describes version [1.4.1](../CHANGELOG.md#141), published on 2026-12-07, and the earlier
', 'This documentation describes version [1.4.1](../CHANGELOG.md#141) and the earlier
'],
                ['[1.4.1 publication record](releases/1.4.1-publication.md) for qualification and Composer integrity evidence,
the [1.4.0 publication record](releases/1.4.0-publication.md), and the [1.3.0 publication record](releases/1.3.0-publication.md) and [1.2.0 publication record](releases/1.2.0-publication.md)
', '[1.4.0 publication record](releases/1.4.0-publication.md) for qualification and Composer integrity evidence,
and the [1.3.0 publication record](releases/1.3.0-publication.md) and [1.2.0 publication record](releases/1.2.0-publication.md)
']
            ],
            'docs/book/architecture.md' => [
                ['[Book](README.md) · [Keyed contract](../reference/idempotency.md) · [v1.4.1 publication record](../releases/1.4.1-publication.md)
', '[Book](README.md) · [Keyed contract](../reference/idempotency.md) · [v1.4.0 publication record](../releases/1.4.0-publication.md)
']
            ],
            'docs/book/introduction.md' => [
                ['[Book](README.md) · [Documentation](../README.md) · [v1.4.1 publication record](../releases/1.4.1-publication.md)
', '[Book](README.md) · [Documentation](../README.md) · [v1.4.0 publication record](../releases/1.4.0-publication.md)
'],
                ['[1.3.0](../../CHANGELOG.md#130), [1.4.0](../../CHANGELOG.md#140) and [1.4.1](../../CHANGELOG.md#141). The publication evidence of
[1.2.0](../releases/1.2.0-publication.md), [1.3.0](../releases/1.3.0-publication.md), [1.4.0](../releases/1.4.0-publication.md) and [1.4.1](../releases/1.4.1-publication.md) is recorded separately.
', '[1.3.0](../../CHANGELOG.md#130) and [1.4.0](../../CHANGELOG.md#140). The publication evidence of
[1.2.0](../releases/1.2.0-publication.md), [1.3.0](../releases/1.3.0-publication.md) and [1.4.0](../releases/1.4.0-publication.md) is recorded separately.
']
            ],
            'docs/release-preparation.md' => [
                ['Version 1.4.1 is the Stable 1.x patch release published on 2026-12-07. Its immutable tag and [publication record](releases/1.4.1-publication.md)
contain the qualified SHA and publication evidence. At qualification, target 1.4.1 was unpublished. At qualification, the latest published release was 1.4.0
', 'At qualification, target 1.4.1 was an unpublished Stable 1.x patch release. At qualification, the latest published release was 1.4.0
'],
                ['contain its own qualified SHA and publication evidence. The immutable 1.3.0 artifact and [publication record](releases/1.3.0-publication.md),
', 'contain its qualified SHA and publication evidence. The immutable 1.3.0 artifact and [publication record](releases/1.3.0-publication.md),
'],
                ['command using its full release-qualified SHA. For 1.4.1, the exact command is:
', 'command using its full release-qualified SHA. For 1.4.0, the exact command was:
'],
                ['composer verify:published -- --version=1.4.1 --sha=458e4e3f9d4d7e4153497776ee048ed328a100d0
', 'composer verify:published -- --version=1.4.0 --sha=72934953316cb64d2494a90a7b7225ad617124ac
'],
                ['For 1.4.1 it ran as the manual workflow ([run 47733123412](https://github.com/Maatify/email-delivery/actions/runs/47733123412)) with that version and SHA.
For 1.4.0, the exact command was `composer verify:published -- --version=1.4.0 --sha=72934953316cb64d2494a90a7b7225ad617124ac`.
', ''],
                ['For 1.4.1, Published Artifact Verification **PASS**: Composer observed `dist` mode, source and dist
references matched the qualified SHA, PHPMailer resolved to 7.4.1, and 113 installed files matched an independent Git export byte for byte,
with Composer 2.11.3 and PHP 8.5.13. See the [publication record](releases/1.4.1-publication.md)
and attached [verification report](https://github.com/Maatify/email-delivery/releases/download/v1.4.1/publication-verification.json).
For 1.4.0 the same check passed with 110 installed files, Composer 2.10.2 and PHP 8.5.13; see its [publication record](releases/1.4.0-publication.md).
', 'For 1.4.0, Published Artifact Verification **PASS**: Composer observed `dist` mode, source and dist
references matched the qualified SHA, and 110 installed files matched an independent Git export byte for byte.
The exact command exited 0 with Composer 2.10.2 and PHP 8.5.13. See the [publication record](releases/1.4.0-publication.md)
and attached [verification report](https://github.com/Maatify/email-delivery/releases/download/v1.4.0/publication-verification.json).
']
            ],
            'docs/releases/1.4.1-notes.md' => [
                ['**Published:** 2026-12-07 UTC · [GitHub Release](https://github.com/Maatify/email-delivery/releases/tag/v1.4.1) · [Packagist](https://packagist.org/packages/maatify/email-delivery#v1.4.1)

**Qualification snapshot (2026-12-07):** at qualification, target 1.4.1 was **unpublished**. At qualification, 1.4.0 was the latest published release. The package is now available at the links above.

**Release-qualified commit:** `458e4e3f9d4d7e4153497776ee048ed328a100d0`.
See the [publication record](1.4.1-publication.md) for qualification, Release Artifact Verification and external Composer integrity evidence.
', '**Qualification snapshot (recorded 2026-12-07):** at qualification, target 1.4.1 was **unpublished**. These notes are not an announcement or proof of current availability.
The latest published release **at qualification** was [1.4.0](https://github.com/Maatify/email-delivery/releases/tag/v1.4.0).
'],
                ['A consumer whose constraint allows 1.4.1 (for example `^1.4`) can adopt it by updating that one
', 'Once 1.4.1 is published, a consumer whose constraint allows it (for example `^1.4`) can adopt it by updating that one
'],
                ['Full Applicable CI and Release Artifact Verification passed on the exact qualified SHA. The published
Composer artifact was then installed in a clean external consumer in `dist` mode; source and dist refs
matched the qualified SHA and all installed package files matched an independent Git export. See the
[publication record](1.4.1-publication.md) for detailed evidence and attached receipts.
', 'Full Applicable CI and Release Artifact Verification are required on the exact qualified SHA before any tag. The publication
record is added only after publication.
']
            ],
            'docs/upgrade.md' => [
                ['[Documentation](README.md) · [API contract](reference/idempotency.md) · [Release preparation](release-preparation.md) · [1.4.1 publication record](releases/1.4.1-publication.md) · [1.4.0 publication record](releases/1.4.0-publication.md) · [1.3.0 publication record](releases/1.3.0-publication.md)
', '[Documentation](README.md) · [API contract](reference/idempotency.md) · [Release preparation](release-preparation.md) · [1.4.0 publication record](releases/1.4.0-publication.md) · [1.3.0 publication record](releases/1.3.0-publication.md)
'],
                ['These instructions cover fresh installs and upgrades to version 1.4.1 (published 2026-12-07) and, in the sections marked as such, the earlier 1.4.0
', 'These instructions cover fresh installs and upgrades to version 1.4.1 and, in the sections marked as such, the earlier 1.4.0
']
            ],
        ];
    }

    /** @return array<string, list<array{string, string}>> live wording => the wording before publication */
    private static function prePublicationWording(): array
    {
        $sha = '458e4e3f9d4d7e4153497776ee048ed328a100d0';
        $release = 'https://github.com/Maatify/email-delivery/releases/tag/v1.4.1';
        return [
            'README.md' => [
                ["At publication update on 2026-12-07, 1.4.1 became the latest published release (published 2026-12-07 UTC).\n"
                    . "Its release-qualified source is `" . $sha . "`; see the [publication record](docs/releases/1.4.1-publication.md)\n"
                    . "for CI, release-artifact and external Composer verification evidence.\n\n", ''],
                ["[publication record](docs/releases/1.4.0-publication.md)). These facts preserve the historical qualification snapshot.\n",
                    "[publication record](docs/releases/1.4.0-publication.md)). These publication facts are a qualification snapshot;\nthey do not assert the package's availability after qualification.\n"],
                ["The exact 1.4.1 version is available from Packagist. Historical qualification instructions: At qualification, install\n"
                    . "`composer require maatify/email-delivery:1.4.0` until 1.4.1 was published; the command above supersedes it. The unpinned",
                    "Run that exact install command when 1.4.1 is available from Packagist. At qualification, install\n"
                    . "`composer require maatify/email-delivery:1.4.0`. The unpinned"],
            ],
            'SECURITY.md' => [
                ["At publication update on 2026-12-07, the latest published version within the supported 1.x line is **1.4.1**.\n"
                    . "It was published on 2026-12-07 from `" . $sha . "`; see the\n"
                    . "[publication record](docs/releases/1.4.1-publication.md).\n\n", ''],
                ['At qualification, the active security-supported major line was 1.x; the supported line remains 1.x.', 'At qualification, the active security-supported major line was 1.x.'],
            ],
            'CHANGELOG.md' => [
                ["[Semantic Versioning](https://semver.org/spec/v2.0.0.html). Published dates below use the corresponding\n"
                    . "GitHub Release publication date in UTC. The latest release is [1.4.1](docs/releases/1.4.1-publication.md);\n"
                    . "see [release preparation](docs/release-preparation.md) for qualification and publication procedures.\n",
                    "[Semantic Versioning](https://semver.org/spec/v2.0.0.html). This file's Unreleased section does not\n"
                    . "publish a version. See [release preparation](docs/release-preparation.md).\n"
                    . "Published dates below use the corresponding GitHub Release publication date in UTC.\n"],
                ['## [1.4.1] - 2026-12-07', '## [1.4.1]'],
                ['[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.1...HEAD', '[Unreleased]: https://github.com/Maatify/email-delivery/compare/v1.4.0...HEAD'],
                ['[1.4.1]: ' . $release . "\n", ''],
            ],
        ];
    }

}
