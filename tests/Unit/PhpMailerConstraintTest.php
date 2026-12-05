<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\TestCase;

/**
 * Guards the declared `phpmailer/phpmailer` range in composer.json.
 *
 * PHPMailer's December 2026 security release fixed eight advisories that affect every earlier release, and no 6.x
 * release carries a fix. A Composer range is the only thing that keeps a consumer off an affected version when
 * advisory blocking is unavailable or switched off (Composer before 2.9, or `policy.advisories.block` set to
 * false), so the range itself has to exclude every affected release.
 *
 * When PHPMailer publishes a further security release, raise FIRST_SECURE_RELEASE, extend KNOWN_EXCLUDED_RELEASES
 * with the releases it supersedes and raise the composer.json range and the CI matrix floor together.
 */
final class PhpMailerConstraintTest extends TestCase
{
    /** The first release whose Packagist artifact, git tag and runtime version string agree and that carries every fix. */
    private const FIRST_SECURE_RELEASE = '7.4.1';

    /**
     * Every published release below FIRST_SECURE_RELEASE that the library's earlier range admitted.
     * 7.4.0 contains the code fixes but reports itself as 7.3.0 (PHPMailer::VERSION and the X-Mailer header), and its
     * git tag was moved after Packagist indexed it, so it is excluded with the affected releases.
     *
     * @var list<string>
     */
    private const KNOWN_EXCLUDED_RELEASES = [
        '6.9.0', '6.9.1', '6.9.2', '6.9.3',
        '6.10.0', '6.11.0', '6.11.1', '6.12.0',
        '7.0.0', '7.0.1', '7.0.2',
        '7.1.0', '7.1.1',
        '7.2.0',
        '7.3.0',
        '7.4.0',
    ];

    public function testNoKnownAffectedReleaseSatisfiesTheDeclaredRange(): void
    {
        $constraint = self::declaredConstraint();

        $admitted = array_values(array_filter(
            self::KNOWN_EXCLUDED_RELEASES,
            static fn (string $version): bool => Semver::satisfies($version, $constraint),
        ));

        self::assertSame([], $admitted, "phpmailer/phpmailer \"$constraint\" admits releases that predate the security fixes.");
    }

    public function testTheFirstSecureReleaseAndLaterCompatibleReleasesAreAdmitted(): void
    {
        $constraint = self::declaredConstraint();

        // A range, not an exact pin: later patch and minor releases of the same major stay installable.
        foreach ([self::FIRST_SECURE_RELEASE, '7.4.2', '7.5.0', '7.99.0'] as $version) {
            self::assertTrue(Semver::satisfies($version, $constraint), "phpmailer/phpmailer \"$constraint\" must admit $version.");
        }
    }

    public function testTheLowestContinuousIntegrationLegIsTheDeclaredFloor(): void
    {
        $constraint = self::declaredConstraint();
        $parser = new VersionParser();
        $lower = $parser->parseConstraints($constraint)->getLowerBound();
        self::assertTrue($lower->isInclusive(), 'The declared range must start at a concrete release.');

        [$lowest, $latest] = self::continuousIntegrationLegs();

        // The matrix leg named "lowest" must install exactly the release the range allows at its floor,
        // otherwise the declared floor is never exercised (or an excluded release is). A caret range's
        // lower bound carries a "-dev" suffix (^7.4.1 starts at 7.4.1.0-dev), which is not a release.
        $floor = preg_replace('/-dev$/', '', $lower->getVersion());
        self::assertSame($floor, $parser->normalize($lowest), "The CI lowest PHPMailer leg ($lowest) must equal the declared floor of \"$constraint\".");
        // The latest leg is itself a constraint (it resolves to the newest release): it must overlap the declared range.
        self::assertTrue(Intervals::haveIntersections($parser->parseConstraints($latest), $parser->parseConstraints($constraint)), "The CI latest PHPMailer leg ($latest) must overlap \"$constraint\".");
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
