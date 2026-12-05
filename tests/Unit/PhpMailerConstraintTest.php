<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the declared `phpmailer/phpmailer` range in composer.json and the CI matrix that exercises it, as documented
 * in docs/ADR-013-PHPMailer-Security-Floor.md.
 *
 * PHPMailer's December 2026 security release (7.4.0) fixed eight advisories that affect every earlier release, and no
 * 6.x release carries a fix. A Composer range is the only thing that keeps a consumer off an affected version when
 * advisory blocking is unavailable or switched off (Composer before 2.9, or `policy.advisories.block` set to
 * false), so the range itself has to exclude every affected release.
 *
 * Two floors, deliberately different:
 *  - the security-fix floor, 7.4.0: the first release that contains the fixes (7.4.0 itself is not affected);
 *  - the accepted floor, 7.4.1: the first release whose Packagist artifact, git tag and runtime version string agree.
 * The declared range starts at the accepted floor, so it also excludes 7.4.0.
 *
 * What is guarded (see violations()): the declared range admits exactly the same releases as the decided range
 * (^7.4.1, compared by mutual containment, so a range that keeps both ends but carves a compatible release out of
 * the middle is caught), and, with a clearer message for the common mistakes, no excluded release is admitted, the
 * accepted floor and later releases of the same major are admitted (a range, not a pin), the range stops at the next
 * major, the lowest CI leg is exactly the floor, and the latest CI leg is exactly the declared range. The negative
 * controls below prove that each way of breaking one of those is detected, and the positive controls that a different
 * spelling of the same range is not.
 *
 * When PHPMailer publishes a further security release, raise ACCEPTED_FLOOR, extend the excluded releases and raise the
 * composer.json range and the CI matrix floor together.
 */
final class PhpMailerConstraintTest extends TestCase
{
    /** The accepted floor: the range starts here. */
    private const ACCEPTED_FLOOR = '7.4.1';

    /** The range ADR-013 decides: from the accepted floor to the next major. The declared range must admit exactly this. */
    private const DECIDED_RANGE = '^' . self::ACCEPTED_FLOOR;

    /**
     * The first release that contains the security fixes. It is not affected, but it is excluded from the range:
     * its tree reports itself as 7.3.0 (PHPMailer::VERSION and the X-Mailer header) and its git tag was moved after
     * Packagist indexed it.
     */
    private const FIRST_FIXED_RELEASE = '7.4.0';

    /**
     * Every published release below FIRST_FIXED_RELEASE that the library's earlier range admitted. All of them are
     * affected by at least one advisory.
     *
     * @var list<string>
     */
    private const AFFECTED_RELEASES = [
        '6.9.0', '6.9.1', '6.9.2', '6.9.3',
        '6.10.0', '6.11.0', '6.11.1', '6.12.0',
        '7.0.0', '7.0.1', '7.0.2',
        '7.1.0', '7.1.1',
        '7.2.0',
        '7.3.0',
    ];

    /** Releases of the accepted floor's major that a range, not a pin, must keep installable. */
    private const LATER_COMPATIBLE_RELEASES = ['7.4.2', '7.4.10', '7.5.0', '7.99.0'];

    public function testTheDeclaredRangeAndTheCiMatrixMatchTheDocumentedDecision(): void
    {
        [$lowest, $latest] = self::continuousIntegrationLegs();

        self::assertSame(
            [],
            self::violations(self::declaredConstraint(), $lowest, $latest),
            'composer.json and the CI matrix must match ADR-013.',
        );
    }

    public function testTheResolvedVersionCheckInTheCiWorkflowIsExactNotAPrefixComparison(): void
    {
        $workflow = self::read('.github/workflows/ci.yml');

        // A prefix test accepts 7.4.10 for the 7.4.1 leg. The step must hold the resolved release to the leg's constraint.
        self::assertStringNotContainsString('str_starts_with', $workflow, 'The resolved PHPMailer must not be compared by prefix.');
        self::assertStringContainsString(
            'Composer\Semver\Semver::satisfies($v, $leg)',
            $workflow,
            'The CI step must check the resolved PHPMailer against the matrix leg with Semver::satisfies().',
        );
    }

    public function testTheDecidedConfigurationHasNoViolation(): void
    {
        // Positive control: the validation accepts exactly what the ADR decides.
        self::assertSame([], self::violations('^7.4.1', '7.4.1', '^7.4.1'));
    }

    /** @return iterable<string, array{string}> */
    public static function equivalentSpellingsOfTheDecidedRange(): iterable
    {
        yield 'an explicit lower and upper bound' => ['>=7.4.1 <8.0'];
        yield 'comma-separated bounds' => ['>=7.4.1,<8.0.0'];
        yield 'a tilde range joined with a caret range' => ['~7.4.1 || ^7.5'];
    }

    #[DataProvider('equivalentSpellingsOfTheDecidedRange')]
    public function testASemanticallyEquivalentSpellingOfTheDecidedRangeHasNoViolation(string $constraint): void
    {
        // Positive control for the equivalence check: it compares what the range admits, not how it is written.
        self::assertSame([], self::violations($constraint, '7.4.1', $constraint));
    }

    /**
     * Negative controls. Each row is a way to break the decision; the validation must report the named problem.
     *
     * @return iterable<string, array{string, string, string, string}> constraint, lowest leg, latest leg, problem
     */
    public static function configurationsThatBreakTheDecision(): iterable
    {
        yield 'a 6.x release kept in the range' => ['^6.9 || ^7.4.1', '7.4.1', '^6.9 || ^7.4.1', 'admits-excluded-release'];
        yield 'an older 7.x floor' => ['^7.0', '7.0.0', '^7.0', 'admits-excluded-release'];
        yield 'the security-fix floor 7.4.0 instead of the accepted floor' => ['^7.4.0', '7.4.0', '^7.4.0', 'admits-excluded-release'];
        yield 'a floor above the accepted floor' => ['^7.4.2', '7.4.2', '^7.4.2', 'rejects-compatible-release'];
        yield 'an exact pin' => ['7.4.1', '7.4.1', '7.4.1', 'rejects-compatible-release'];
        yield 'a tilde range that stops at the next minor' => ['~7.4.1', '7.4.1', '~7.4.1', 'rejects-compatible-release'];
        yield 'a range that continues into the next major' => ['^7.4.1 || ^8.0', '7.4.1', '^7.4.1 || ^8.0', 'not-capped-at-next-major'];
        yield 'an open upper end' => ['>=7.4.1', '7.4.1', '>=7.4.1', 'not-capped-at-next-major'];
        yield 'a compatible release carved out of the range (one the samples do not probe)' => ['^7.4.1 !=7.6.0', '7.4.1', '^7.4.1 !=7.6.0', 'not-equivalent-to-the-decided-range'];
        yield 'a compatible patch release carved out of the range' => ['^7.4.1 !=7.4.5', '7.4.1', '^7.4.1 !=7.4.5', 'not-equivalent-to-the-decided-range'];
        yield 'a wider range is not equivalent either' => ['^7.4.1 || ^8.0', '7.4.1', '^7.4.1 || ^8.0', 'not-equivalent-to-the-decided-range'];
        yield 'a lowest leg below the floor' => ['^7.4.1', '7.4.0', '^7.4.1', 'lowest-leg-not-floor'];
        yield 'a lowest leg on an affected release' => ['^7.4.1', '6.9.0', '^7.4.1', 'lowest-leg-not-floor'];
        yield 'a lowest leg that only starts with the floor' => ['^7.4.1', '7.4.10', '^7.4.1', 'lowest-leg-not-floor'];
        yield 'a latest leg that is an exact pin' => ['^7.4.1', '7.4.1', '7.4.1', 'latest-leg-not-the-range'];
        yield 'a latest leg that is a narrower tilde range' => ['^7.4.1', '7.4.1', '~7.4.1', 'latest-leg-not-the-range'];
        yield 'a latest leg wider than the range' => ['^7.4.1', '7.4.1', '^7.4.1 || ^8.0', 'latest-leg-not-the-range'];
        yield 'a latest leg on the dropped 6.x line' => ['^7.4.1', '7.4.1', '^6.9', 'latest-leg-not-the-range'];
    }

    #[DataProvider('configurationsThatBreakTheDecision')]
    public function testEachWayOfBreakingTheDecisionIsDetected(string $constraint, string $lowest, string $latest, string $problem): void
    {
        $found = self::violations($constraint, $lowest, $latest);

        self::assertNotSame([], $found, "range \"$constraint\", lowest leg \"$lowest\", latest leg \"$latest\" must be reported.");
        self::assertStringContainsString(
            $problem,
            implode("\n", $found),
            "range \"$constraint\", lowest leg \"$lowest\", latest leg \"$latest\" must be reported as $problem.",
        );
    }

    /**
     * Every way the given range and CI legs depart from ADR-013, each as "<kind>: <detail>". Empty when none does.
     *
     * @return list<string>
     */
    private static function violations(string $constraint, string $lowestLeg, string $latestLeg): array
    {
        $parser = new VersionParser();
        $problems = [];

        foreach ([...self::AFFECTED_RELEASES, self::FIRST_FIXED_RELEASE] as $version) {
            if (Semver::satisfies($version, $constraint)) {
                $problems[] = "admits-excluded-release: \"$constraint\" admits $version.";
            }
        }

        // A range, not an exact pin: the accepted floor and later releases of the same major stay installable.
        foreach ([self::ACCEPTED_FLOOR, ...self::LATER_COMPATIBLE_RELEASES] as $version) {
            if (!Semver::satisfies($version, $constraint)) {
                $problems[] = "rejects-compatible-release: \"$constraint\" does not admit $version.";
            }
        }

        $parsed = $parser->parseConstraints($constraint);

        // Semantic equivalence with the decided range, by containment in both directions: it admits nothing the
        // decided range excludes and excludes nothing it admits. The release samples above only probe a few versions.
        $decided = $parser->parseConstraints(self::DECIDED_RANGE);
        if (!Intervals::isSubsetOf($parsed, $decided) || !Intervals::isSubsetOf($decided, $parsed)) {
            $problems[] = "not-equivalent-to-the-decided-range: \"$constraint\" must admit exactly the same releases as \"" . self::DECIDED_RANGE . '".';
        }

        // The range stops at the next major, as the range it replaced did.
        $nextMajor = ((int) explode('.', self::ACCEPTED_FLOOR)[0]) + 1;
        $upper = $parsed->getUpperBound();
        if ($upper->isInclusive() || $upper->getVersion() !== $parser->normalize($nextMajor . '.0.0-dev')) {
            $problems[] = "not-capped-at-next-major: \"$constraint\" must end before $nextMajor.0.0.";
        }

        // The lowest matrix leg is exactly the release the range allows at its floor, otherwise the floor is never
        // exercised. A caret range's lower bound carries a "-dev" suffix (^7.4.1 starts at 7.4.1.0-dev), which is not a release.
        $lower = $parsed->getLowerBound();
        $floor = preg_replace('/-dev$/', '', $lower->getVersion());
        // That the floor is the accepted floor follows from the two checks above: 7.4.0 is excluded and 7.4.1 is admitted.
        if (!$lower->isInclusive() || $parser->normalize($lowestLeg) !== $floor) {
            $problems[] = "lowest-leg-not-floor: the lowest leg \"$lowestLeg\" must be exactly the release \"$constraint\" starts at.";
        }

        // The latest leg is the declared range itself, so it resolves to the newest release the range allows. A leg that
        // merely overlaps the range (an exact pin, a narrower range, a wider one) would let the range drift from what CI runs.
        if ($latestLeg !== $constraint) {
            $problems[] = "latest-leg-not-the-range: the latest leg \"$latestLeg\" must equal the declared range \"$constraint\".";
        }

        return $problems;
    }

    private static function declaredConstraint(): string
    {
        $composer = json_decode(self::read('composer.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);
        $constraint = $require['phpmailer/phpmailer'] ?? null;
        self::assertIsString($constraint, 'composer.json must declare phpmailer/phpmailer.');

        return $constraint;
    }

    /** @return array{string, string} The lowest and the latest PHPMailer legs of the CI matrix. */
    private static function continuousIntegrationLegs(): array
    {
        $workflow = self::read('.github/workflows/ci.yml');
        if (preg_match('/^\s*phpmailer:\s*\[\s*"([^"]+)"\s*,\s*"([^"]+)"\s*\]\s*$/m', $workflow, $legs) !== 1) {
            self::fail('The CI matrix must list the lowest and the latest PHPMailer legs.');
        }

        return [$legs[1], $legs[2]];
    }

    private static function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        self::assertIsString($contents, "$relativePath must be readable.");

        return $contents;
    }
}
