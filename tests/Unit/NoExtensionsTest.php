<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit;

use Himelali\URLKit\Exceptions\URLException;
use PHPUnit\Framework\TestCase;

/**
 * The documented fallbacks without ext-intl and ext-mbstring.
 *
 * vendor/autoload.php loads Symfony polyfills (via the Laravel dev dependencies) that define
 * idn_to_ascii() and mb_strtolower(), so an in-process test can never see the real fallback. This
 * test therefore runs tests/Support/fallback-probe.php with "php -n" (no extensions, no vendor).
 */
final class NoExtensionsTest extends TestCase
{
    /**
     * @var array<string, mixed>|null
     */
    private static ?array $results = null;

    public static function setUpBeforeClass(): void
    {
        $probe = dirname(__DIR__) . '/Support/fallback-probe.php';
        $process = proc_open([PHP_BINARY, '-n', $probe], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return;
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $decoded = json_decode($output, true);
        self::$results = is_array($decoded) ? $decoded : null;
    }

    protected function setUp(): void
    {
        if (self::$results === null) {
            self::markTestSkipped('The fallback probe could not be run with "php -n".');
        }

        $environment = self::$results['environment'] ?? [];
        if (!is_array($environment) || ($environment['intl'] ?? true) || ($environment['idn_to_ascii'] ?? true)) {
            self::markTestSkipped('This PHP build has intl compiled in, so the fallback cannot be observed.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function probeResult(string $key): array
    {
        $result = self::$results[$key] ?? null;
        self::assertIsArray($result, $key);

        return $result;
    }

    private static function probeValue(string $key): mixed
    {
        $result = self::probeResult($key);
        self::assertTrue($result['ok'], $key . ': ' . ($result['message'] ?? ''));

        return $result['value'];
    }

    public function testTheProbeReallyRunsWithoutExtensionsOrPolyfills(): void
    {
        self::assertSame(
            ['intl' => false, 'mbstring' => false, 'idn_to_ascii' => false, 'mb_strtolower' => false],
            self::$results['environment'] ?? null,
        );
    }

    public function testUnicodeHostsAreAcceptedButNeverConvertedSilently(): void
    {
        self::assertTrue(self::probeValue('unicode_host_is_valid'));

        foreach (['unicode_to_ascii', 'punycode_to_unicode', 'canonicalize_unicode_host'] as $key) {
            $result = self::probeResult($key);
            self::assertFalse($result['ok'], $key . ' must fail loudly without intl.');
            self::assertSame(URLException::class, $result['error'], $key);
            self::assertStringContainsString('"intl" extension is required', (string) $result['message']);
        }
    }

    public function testAsciiAndPunycodeWorkWithoutIntl(): void
    {
        self::assertSame('example.com', self::probeValue('ascii_normalized'));
        self::assertSame('example.co.uk', self::probeValue('registrable_domain'));
        self::assertSame(
            'xn--55qx5d.cn',
            self::probeValue('punycode_suffix'),
            'The compiled suffix list contains punycode rules.',
        );
    }

    public function testDomainHelpersReturnNullInsteadOfWrongAnswers(): void
    {
        self::assertNull(self::probeValue('unicode_hostname'));
        self::assertNull(self::probeValue('unicode_domain'));
    }

    /**
     * Regression guard for the Phase 11 SSRF finding: without intl, "１２７.０.０.１" cannot be mapped
     * to 127.0.0.1 the way browsers and libcurl map it, so it must be refused, never judged as a name.
     */
    public function testSecurityChecksFailClosedForUnmappableUnicodeHosts(): void
    {
        self::assertSame([
            'https://example.com/' => [],
            'http://127.0.0.1/' => ['PrivateNetwork'],
            'http://１２７.０.０.１/' => ['InvalidHost'],
            'http://169。254。169。254/' => ['InvalidHost'],
            'https://bücher.de/' => ['InvalidHost'],
        ], self::probeValue('security'));
    }

    public function testCaseFoldingIsLimitedToAscii(): void
    {
        self::assertTrue(self::probeValue('origin_equal'));
        self::assertSame('https://bÜcher.de/', self::probeValue('normalize_unicode_host'));
    }

    public function testSlugFallbacks(): void
    {
        self::assertSame('creme-brulee-strasse', self::probeValue('slug_latin'));
        self::assertSame('', self::probeValue('slug_cyrillic'), 'Non-Latin scripts cannot be romanized without intl.');
        self::assertSame(
            'Москва-Сити',
            self::probeValue('sanitize_cyrillic'),
            'Without mbstring, only ASCII is lowercased.',
        );
    }
}
