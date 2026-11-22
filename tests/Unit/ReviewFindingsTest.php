<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit;

use Himelali\URLKit\Managers\Builder;
use Himelali\URLKit\Managers\ComparisonManager;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Managers\PathManager;
use Himelali\URLKit\Managers\SlugManager;
use Himelali\URLKit\Managers\TemplateManager;
use Himelali\URLKit\Managers\Validator;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the independent core-correctness review (Phase 11). Each case is the reviewer's repro.
 */
final class ReviewFindingsTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    /**
     * Finding 1: "a[PHP_INT_MAX]=1&a[]=2" made toArray() throw an uncaught \Error.
     */
    public function testQueryWithMaximumIntegerKeyDoesNotThrow(): void
    {
        $url = 'http://a/?a[9223372036854775807]=1&a[]=2';

        self::assertIsBool(UrlKit::isCanonical($url));
        self::assertSame(
            ['a' => [PHP_INT_MAX => '1']],
            UrlKit::getQueries($url),
            'The unappendable value is skipped, as PHP cannot store it.',
        );
        self::assertSame(1, UrlKit::queryCount($url));
        self::assertIsString(UrlKit::canonicalize($url));
    }

    /**
     * Finding 2: relative() returned references that resolve elsewhere, or threw.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function relativeCases(): iterable
    {
        yield 'rootless target, absolute base path' => ['foo:a/b', 'foo:/a/b'];
        yield 'empty target path' => ['foo:', 'foo:/a/b'];
        yield 'rootless target and base' => ['foo:x', 'foo:a/b'];
        yield 'no authority vs empty authority' => ['file:/etc/hosts', 'file:///home/user/'];
        yield 'urn' => ['urn:a:b', 'urn:/x/y'];
        yield 'dot segments in base' => ['https://example.com/a/b', 'https://example.com/a/./b'];
    }

    #[DataProvider('relativeCases')]
    public function testRelativeAlwaysResolvesBack(string $target, string $base): void
    {
        $builder = new Builder();
        $relative = $builder->relative($target, $base);

        self::assertSame(
            $builder->resolve($base, $target)->toString(),
            $builder->resolve($base, $relative)->toString(),
            'via "' . $relative . '"',
        );
    }

    /**
     * Finding 3: a query component starting with "?" lost that character.
     */
    public function testLeadingQuestionMarkInTheQueryIsKept(): void
    {
        self::assertSame(['?a' => '1'], UrlKit::getQueries('http://x/??a=1'));
        self::assertSame('http://x/??a=1&b=2', UrlKit::setQuery('http://x/??a=1', 'b', '2'));
        self::assertTrue(UrlKit::hasQuery('http://x/??a=1', '?a'));
        self::assertSame(
            'https://example.com/?q=1',
            UrlKit::withQuery('https://example.com/', '?q=1'),
            'User-facing setters still accept a leading "?".',
        );
    }

    /**
     * Finding 4: normalizePath()/cleanPath() removed dots before decoding and touched relative paths.
     */
    public function testNormalizePathFollowsRfcOrderAndKeepsRelativePaths(): void
    {
        $paths = new PathManager();
        $once = $paths->normalizePath('http://a/b/%2E%2E/c');

        self::assertSame('http://a/c', $once->toString());
        self::assertSame('http://a/c', $paths->normalizePath($once)->toString());
        self::assertSame('../a', $paths->normalizePath('../a')->toString());
        self::assertSame('http://a/c', $paths->cleanPath('http://a//b/%2e%2E/c/')->toString());
        self::assertSame(UrlKit::normalize('http://a/b/%2E%2E/c'), $once->toString());
    }

    /**
     * Finding 5: dot-segment removal was quadratic (1 MB took over 6 seconds).
     */
    public function testDotSegmentRemovalIsLinear(): void
    {
        $path = '/' . str_repeat('a/', 500_000) . '../b';

        $start = microtime(true);
        $result = (new URLPath($path))->withoutDotSegments()->value();
        $elapsed = microtime(true) - $start;

        self::assertSame('/' . str_repeat('a/', 499_999) . 'b', $result);
        self::assertLessThan(1.0, $elapsed, 'A 1 MB path must not take quadratic time.');
    }

    /**
     * The linear implementation must equal the RFC 3986 5.2.4 algorithm on every input.
     */
    public function testLinearDotSegmentRemovalMatchesTheRfcAlgorithm(): void
    {
        mt_srand(5240);
        $pieces = ['', '.', '..', 'a', 'b', '.a', 'a.', '...', '%2E'];

        for ($i = 0; $i < 20_000; $i++) {
            $path = mt_rand(0, 1) === 1 ? '/' : '';
            for ($n = mt_rand(0, 6); $n > 0; $n--) {
                $path .= $pieces[mt_rand(0, count($pieces) - 1)] . (mt_rand(0, 3) > 0 ? '/' : '');
            }

            self::assertSame(
                self::rfc5524($path),
                (new URLPath($path))->withoutDotSegments()->value(),
                'Path: "' . $path . '"',
            );
        }
    }

    /**
     * Finding 7: "ignore order" comparisons confused bare keys with empty values and disagreed.
     */
    public function testIgnoreOrderComparisonsAgree(): void
    {
        $comparison = new ComparisonManager();

        self::assertTrue($comparison->compareQuery('http://a/?a&a=', 'http://a/?a=&a', true));
        self::assertTrue($comparison->compareQuery('http://a/?a=2&a=1', 'http://a/?a=1&a=2', true));
        self::assertTrue($comparison->equivalent('http://a/?a=2&a=1', 'http://a/?a=1&a=2', true));
        self::assertFalse(
            $comparison->equivalent('http://a/?a', 'http://a/?a=', true),
            'A bare key still differs from an empty value.',
        );
        self::assertFalse(
            $comparison->equivalent('http://a/?', 'http://a/', true),
            'An empty query still differs from none.',
        );
    }

    /**
     * Finding 8: C1 controls and bidi formatting characters are not valid in IRIs (RFC 3987).
     *
     * @return iterable<string, array{string}>
     */
    public static function invisibleCharacters(): iterable
    {
        yield 'NEL (C1)' => ["\u{85}"];
        yield 'C1 range end' => ["\u{9F}"];
        yield 'right-to-left override' => ["\u{202E}"];
        yield 'left-to-right mark' => ["\u{200E}"];
        yield 'first strong isolate' => ["\u{2068}"];
        yield 'arabic letter mark' => ["\u{61C}"];
        yield 'line separator' => ["\u{2028}"];
        yield 'byte order mark' => ["\u{FEFF}"];
    }

    #[DataProvider('invisibleCharacters')]
    public function testInvisibleControlCharactersAreRejected(string $character): void
    {
        $validator = new Validator();

        self::assertFalse($validator->isValid('http://a.com/' . $character . 'gpj.exe'));
        self::assertFalse($validator->isValidReference('/x?q=' . $character));
        self::assertNull(UrlKit::parse('http://a.com/#' . $character));
        self::assertTrue($validator->isValid('http://a.com/ঢাকা?q=café'), 'Ordinary Unicode stays valid.');
    }

    /**
     * Finding 9: canonicalize() threw on a URL that isValid() accepts.
     */
    public function testCanonicalizeDoesNotThrowOnRegNameHosts(): void
    {
        self::assertIsString((new Normalizer())->canonicalize('http://,exampleü/')->toString());
    }

    /**
     * Finding 10: interpolate() read the text after "scheme:" as a placeholder.
     */
    public function testInterpolateSkipsAnySchemePrefix(): void
    {
        $templates = new TemplateManager();

        self::assertSame('mailto:support', $templates->interpolate('mailto:support', []));
        self::assertSame('tel:+1555', $templates->interpolate('tel:+1555', []));
        self::assertSame('urn:isbn:7', $templates->interpolate('urn:isbn::n', ['n' => 7]));
    }

    /**
     * Finding 11: backslashes in a slug separator were interpreted by preg_replace().
     */
    public function testSlugSeparatorsAreLiteral(): void
    {
        $slugs = new SlugManager();

        self::assertSame('a\\\\b', $slugs->slug('a b', '\\\\'));
        self::assertSame('a$b', $slugs->slug('a b', '$'));
        self::assertSame('ঢাকা\\শহর', $slugs->sanitize('ঢাকা শহর', '\\'));
    }

    /**
     * Finding 6 (documented, not changed): the port is stored as an integer.
     */
    public function testPortSpellingIsTheDocumentedException(): void
    {
        self::assertSame('http://a.com:80/', URLComponents::fromString('http://a.com:080/')->toString());
        self::assertSame('http://a.com/', URLComponents::fromString('http://a.com:/')->toString());
    }

    /**
     * Reference implementation: RFC 3986 section 5.2.4, transcribed literally (quadratic, test only).
     */
    private static function rfc5524(string $input): string
    {
        $output = '';
        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = substr($input, 2);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = substr($input, 3);
                $output = self::dropLast($output);
            } elseif ($input === '/..') {
                $input = '/';
                $output = self::dropLast($output);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $next = strpos($input, '/', 1);
                $output .= $next === false ? $input : substr($input, 0, $next);
                $input = $next === false ? '' : substr($input, $next);
            }
        }

        return $output;
    }

    private static function dropLast(string $output): string
    {
        $slash = strrpos($output, '/');

        return $slash === false ? '' : substr($output, 0, $slash);
    }
}
