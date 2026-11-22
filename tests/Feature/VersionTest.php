<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\UrlKit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expectations are derived from UrlKit::VERSION, so these tests keep working after a version bump.
 */
final class VersionTest extends TestCase
{
    private const SEMVER = '/^(\d+)\.(\d+)\.(\d+)(-[0-9A-Za-z]+(\.[0-9A-Za-z]+)*)?$/D';

    public function testVersionIsSemanticVersion(): void
    {
        self::assertSame(UrlKit::VERSION, UrlKit::version());
        self::assertMatchesRegularExpression(self::SEMVER, UrlKit::VERSION);
    }

    public function testCompareWithTheInstalledVersion(): void
    {
        [$major, $minor, $patch] = self::parts();

        self::assertTrue(UrlKit::versionCompare(UrlKit::VERSION, '=='));
        self::assertFalse(UrlKit::versionCompare(UrlKit::VERSION, '!='));
        self::assertTrue(UrlKit::versionCompare(UrlKit::VERSION), 'The default operator is >=.');
        self::assertTrue(UrlKit::versionCompare("{$major}"));
        self::assertTrue(UrlKit::versionCompare("{$major}.{$minor}", '>='));
        self::assertTrue(UrlKit::versionCompare(($major + 1) . '.0', '<'));
        self::assertFalse(UrlKit::versionCompare(($major + 1) . '.0'));
        self::assertTrue(UrlKit::versionCompare("{$major}.{$minor}." . ($patch + 1), '<'));
        self::assertTrue(UrlKit::versionCompare("{$major}.{$minor}.{$patch}", '<='));
        self::assertFalse(UrlKit::versionCompare("{$major}.{$minor}.{$patch}", '>'));
    }

    public function testShortVersionsArePaddedWithZeros(): void
    {
        [$major, $minor, $patch] = self::parts();

        // version_compare() alone ranks "1.0" below "1.0.0"; versionCompare() treats them as equal.
        self::assertSame($patch === 0, UrlKit::versionCompare("{$major}.{$minor}", '=='));
        self::assertSame($minor === 0 && $patch === 0, UrlKit::versionCompare("{$major}", '=='));
        self::assertSame($minor === 0 && $patch === 0, UrlKit::versionCompare("{$major}", '<='));
    }

    public function testAReleaseIsNewerThanItsPreReleases(): void
    {
        [$major, $minor, $patch, $preRelease] = self::parts();
        if ($preRelease !== null) {
            self::markTestSkipped('The installed version is itself a pre-release.');
        }

        self::assertTrue(UrlKit::versionCompare("{$major}.{$minor}.{$patch}-beta.1", '>'));
        self::assertTrue(UrlKit::versionCompare("{$major}.{$minor}.{$patch}-rc1", '!='));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidComparisons(): iterable
    {
        yield 'empty' => ['', '>='];
        yield 'v prefix' => ['v1.0', '>='];
        yield 'four parts' => ['1.2.3.4', '>='];
        yield 'empty part' => ['1..0', '>='];
        yield 'trailing space' => ['1.0 ', '>='];
        yield 'empty pre-release' => ['1.0-', '>='];
        yield 'constraint syntax' => ['^1.0', '>='];
        yield 'word operator' => ['1.0', 'gt'];
        yield 'single equals' => ['1.0', '='];
        yield 'diamond' => ['1.0', '<>'];
    }

    #[DataProvider('invalidComparisons')]
    public function testInvalidInputThrows(string $version, string $operator): void
    {
        $this->expectException(URLException::class);
        UrlKit::versionCompare($version, $operator);
    }

    /**
     * The constant must be bumped together with the release documents.
     */
    public function testVersionMatchesTheReleaseDocuments(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertFileExists(
            $root . '/.github/release-notes/v' . UrlKit::VERSION . '.md',
            'Release notes for UrlKit::VERSION.',
        );
        self::assertStringContainsString(
            UrlKit::VERSION,
            (string) file_get_contents($root . '/CHANGELOG.md'),
            'CHANGELOG.md names UrlKit::VERSION.',
        );

        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $alias = $composer['extra']['branch-alias']['dev-main'] ?? null;
        self::assertSame(self::parts()[0] . '.x-dev', $alias, 'The Composer branch alias matches the major version.');
    }

    /**
     * @return array{int, int, int, ?string}
     */
    private static function parts(): array
    {
        preg_match(self::SEMVER, UrlKit::VERSION, $m);

        return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) && $m[4] !== '' ? $m[4] : null];
    }
}
