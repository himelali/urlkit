<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Builder;
use Himelali\URLKit\Managers\ComparisonManager;
use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\Managers\ExtractionManager;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Managers\Parser;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Managers\SignatureManager;
use Himelali\URLKit\Managers\Validator;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLQuery;
use PHPUnit\Framework\TestCase;

/**
 * Property-based tests: invariants that must hold for every input, checked on thousands of
 * generated URLs. The generator is seeded, so a failure always reproduces; the failing input is
 * part of the assertion message. Explore other inputs with URLKIT_PROPERTY_SEED=<int>.
 */
final class PropertyTest extends TestCase
{
    private const SEED = 20261122;
    private const CASES = 4000;

    private const SCHEMES = ['', 'http:', 'https:', 'HTTPS:', 'ftp:', 'ws:', 'mailto:', 'myapp:', 'urn:', 'a+b.c-d:'];
    private const USERINFO = ['', 'user@', 'u:p@', ':p@', 'a%40b:c%3Ad@', 'x:y:z@'];
    private const HOSTS = [
        'example.com', 'EXAMPLE.com', 'www.example.co.uk', 'a.b.c.d', 'example.com.', 'localhost', '127.0.0.1',
        '[::1]', '[2001:DB8:0:0::1]', '[::ffff:127.0.0.1]', 'bücher.de', 'xn--bcher-kva.de', '2130706433',
        '0x7f.1', 'exa!mple.com', 'ex%41mple.com', '_dmarc.example.com', '', 'a-b.example',
    ];
    private const PORTS = ['', ':', ':0', ':80', ':443', ':8080', ':0080', ':65535'];
    private const SEGMENTS = [
        '',
        'a',
        'B',
        '.',
        '..',
        'b%20c',
        '%7e',
        '%7E',
        '%2f',
        'ঢাকা',
        'a:b',
        'x;y=1',
        'é',
        '~u',
        '%41',
        '@',
        '!$&\'()*+,;=',
    ];
    private const QUERY_PARTS = [
        'a=1',
        'a=2',
        'a',
        'b=',
        'a[]=x',
        'a[b]=y',
        'c=%26',
        'd=x+y',
        'e=%20',
        '',
        '0=z',
        'k=v/?',
        'q=café',
        'u%5Bv%5D=w',
    ];
    private const FRAGMENTS = ['', 'top', 'a/b?c', '%20', 'é', '#'];

    private static function seed(): int
    {
        $seed = getenv('URLKIT_PROPERTY_SEED');

        return is_string($seed) && preg_match('/^\d{1,9}$/D', $seed) === 1 ? (int) $seed : self::SEED;
    }

    /**
     * @return list<string>
     */
    private static function urls(): array
    {
        mt_srand(self::seed());
        $pick = static fn (array $items): string => $items[mt_rand(0, count($items) - 1)];
        $urls = [];

        for ($i = 0; $i < self::CASES; $i++) {
            $url = $pick(self::SCHEMES);

            if (mt_rand(0, 4) > 0) {
                $url .= '//' . (mt_rand(
                    0,
                    3,
                ) === 0 ? $pick(self::USERINFO) : '') . $pick(self::HOSTS) . (mt_rand(
                    0,
                    2,
                ) === 0 ? $pick(self::PORTS) : '');
            }

            $segments = [];
            for ($s = mt_rand(0, 5); $s > 0; $s--) {
                $segments[] = $pick(self::SEGMENTS);
            }
            $path = implode('/', $segments);
            $url .= mt_rand(0, 3) === 0 ? $path : '/' . $path;

            if (mt_rand(0, 2) === 0) {
                $parts = [];
                for ($q = mt_rand(0, 4); $q > 0; $q--) {
                    $parts[] = $pick(self::QUERY_PARTS);
                }
                $url .= '?' . implode('&', $parts);
            }

            if (mt_rand(0, 4) === 0) {
                $url .= '#' . $pick(self::FRAGMENTS);
            }

            $urls[] = $url;
        }

        return $urls;
    }

    /**
     * @return list<URLComponents>
     */
    private static function parsed(): array
    {
        $parser = new Parser();
        $parsed = [];
        foreach (self::urls() as $url) {
            $components = $parser->tryParse($url);
            if ($components !== null) {
                $parsed[] = $components;
            }
        }

        return $parsed;
    }

    public function testTheGeneratorCoversValidAndInvalidInput(): void
    {
        $parsed = count(self::parsed());

        self::assertGreaterThan(self::CASES * 0.4, $parsed, 'Most generated URLs should be valid references.');
        self::assertLessThan(self::CASES, $parsed, 'Some generated URLs must be invalid.');
    }

    public function testParsingEitherSucceedsOrThrowsInvalidURLException(): void
    {
        $parser = new Parser();

        foreach (self::urls() as $url) {
            try {
                $parser->parse($url);
            } catch (InvalidURLException) {
                // Expected for malformed input; any other exception type fails the test.
            }
        }

        $this->addToAssertionCount(self::CASES);
    }

    public function testSerializationRoundTripsExactly(): void
    {
        $parser = new Parser();

        foreach (self::parsed() as $components) {
            $string = $components->toString();
            $reparsed = $parser->tryParse($string);

            self::assertNotNull($reparsed, 'toString() must produce a parseable URL: ' . $string);
            self::assertSame(
                $components->toArray(),
                $reparsed->toArray(),
                'Reparsing changed the components: ' . $string,
            );
        }
    }

    public function testParsingPreservesTheInputExceptDocumentedPortForms(): void
    {
        $parser = new Parser();

        foreach (self::urls() as $url) {
            $components = $parser->tryParse($url);
            if ($components === null) {
                continue;
            }

            // Documented canonicalizations: an empty port (":") is dropped, leading zeros are removed.
            $expected = preg_replace_callback('~^([^/?#]*//[^/?#]*?):(\d*)(?=[/?#]|$)~', static function (
                array $m,
            ): string {
                return $m[2] === '' ? $m[1] : $m[1] . ':' . (int) $m[2];
            }, $url) ?? $url;

            self::assertSame($expected, $components->toString(), 'Input: ' . $url);
        }
    }

    public function testNormalizeIsIdempotentAndEquivalent(): void
    {
        $normalizer = new Normalizer();
        $comparison = new ComparisonManager($normalizer);

        foreach (self::parsed() as $components) {
            $once = $normalizer->normalize($components);
            $twice = $normalizer->normalize($once);

            self::assertSame(
                $once->toString(),
                $twice->toString(),
                'normalize() is not idempotent for: ' . $components,
            );
            self::assertNotNull(
                (new Parser())->tryParse($once->toString()),
                'normalize() produced an unparseable URL from: ' . $components,
            );
            self::assertTrue(
                $comparison->equivalent($components, $once),
                'A URL must be equivalent to its normalized form: ' . $components,
            );
            self::assertTrue(
                $normalizer->isNormalized($once),
                'isNormalized() disagrees with normalize() for: ' . $once,
            );
        }
    }

    public function testNormalizedEncodingIsValidAndAsciiOnly(): void
    {
        $normalizer = new Normalizer();

        foreach (self::parsed() as $components) {
            $normalized = $normalizer->normalize($components);
            $withoutHost = $normalized->withHost(null);

            self::assertMatchesRegularExpression(
                '/^[\x21-\x7E]*$/D',
                $withoutHost->toString(),
                'Non-ASCII left outside the host: ' . $normalized,
            );
            self::assertDoesNotMatchRegularExpression(
                '/%[0-9a-f][a-f]|%[a-f][0-9a-f]/',
                $normalized->path() . $normalized->query() . $normalized->fragment(),
                'Lowercase escape left: ' . $normalized,
            );
        }
    }

    public function testCanonicalizeIsIdempotent(): void
    {
        $normalizer = new Normalizer();

        foreach (self::parsed() as $components) {
            try {
                $once = $normalizer->canonicalize($components);
            } catch (URLException) {
                continue; // e.g. hosts that are not valid IDNs cannot be converted to punycode
            }

            self::assertSame(
                $once->toString(),
                $normalizer->canonicalize($once)->toString(),
                'canonicalize() is not idempotent for: ' . $components,
            );
            self::assertTrue($normalizer->isCanonical($once), 'isCanonical() disagrees for: ' . $once);
        }
    }

    public function testPredicatesNeverThrow(): void
    {
        $validator = new Validator();
        $security = new SecurityManager(dns: new FakeDNSResolver());
        $comparison = new ComparisonManager();

        foreach (self::urls() as $url) {
            $validator->isValid($url);
            $validator->isLocal($url);
            $validator->isLoopback($url);
            $validator->isExternal($url, 'https://example.com/');
            $validator->isSameOrigin($url, 'https://example.com/');
            $validator->isSameDomain($url, 'https://example.com/');
            $validator->hasExtension($url, 'pdf');
            $security->check($url);
            $security->isSafeRedirect($url, 'https://example.com/');
            $security->sanitizeURL($url);
            $security->isPrivateHost($url);
            $comparison->equivalent($url, $url);
            $comparison->matches($url, 'https://*.example.com/**');
        }

        $this->addToAssertionCount(self::CASES);
    }

    public function testSafeRedirectsNeverLeaveTheAllowedHosts(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());
        $base = 'https://example.com/app';

        foreach (self::urls() as $url) {
            if (!$security->isSafeRedirect($url, $base)) {
                continue;
            }

            $target = (new Builder())->resolve($base, $url);
            self::assertSame(
                'example.com',
                strtolower(rtrim((string) $target->host(), '.')),
                'A safe redirect left the host: ' . $url,
            );
            self::assertContains(
                strtolower((string) $target->scheme()),
                ['http', 'https'],
                'A safe redirect changed scheme: ' . $url,
            );
            self::assertNull($target->username(), 'A safe redirect carries credentials: ' . $url);
        }
    }

    public function testSanitizedLinksAreSafeAndStable(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());

        foreach (self::urls() as $url) {
            $clean = $security->sanitizeURL($url);
            if ($clean === null) {
                continue;
            }

            self::assertNotNull(
                (new Parser())->tryParse($clean),
                'sanitizeURL() returned an unparseable URL for: ' . $url,
            );
            self::assertSame($clean, $security->sanitizeURL($clean), 'sanitizeURL() is not idempotent for: ' . $url);
            self::assertDoesNotMatchRegularExpression(
                '/^\s*(?:javascript|data|vbscript|file):/i',
                $clean,
                'Dangerous scheme survived: ' . $url,
            );
        }
    }

    public function testRelativeIsTheInverseOfResolve(): void
    {
        $builder = new Builder();
        $bases = [
            'https://example.com/a/b/c?q=1',
            'https://example.com/',
            'https://example.com',
            'http://u@example.com:8080/x/',
        ];

        foreach (self::parsed() as $target) {
            foreach ($bases as $base) {
                if ($target->scheme() === null) {
                    continue;
                }

                $relative = $builder->relative($target, $base);

                self::assertSame(
                    $builder->resolve($base, $target)->toString(),
                    $builder->resolve($base, $relative)->toString(),
                    sprintf('relative("%s", "%s") = "%s" does not resolve back.', $target, $base, $relative),
                );
            }
        }
    }

    public function testComponentEncodersAreIdempotentAndValid(): void
    {
        $encoder = new Encoder();
        mt_srand(self::seed() + 1);

        for ($i = 0; $i < self::CASES; $i++) {
            $raw = '';
            for ($c = mt_rand(0, 20); $c > 0; $c--) {
                $raw .= mt_rand(0, 3) === 0 ? [
                    'é',
                    'ঢ',
                    '%',
                    '%4',
                    '%41',
                    '%zz',
                    '/',
                    '?',
                    '#',
                    '[',
                    ']',
                    ' ',
                    "\t",
                    '"',
                    '<',
                    '\\',
                ][mt_rand(0, 15)] : chr(mt_rand(0x21, 0x7E));
            }

            $path = $encoder->encodePath($raw);
            $query = $encoder->encodeQuery($raw);
            $fragment = $encoder->encodeFragment($raw);

            self::assertSame($path, $encoder->encodePath($path), 'encodePath() not idempotent: ' . $raw);
            self::assertSame($query, $encoder->encodeQuery($query), 'encodeQuery() not idempotent: ' . $raw);
            self::assertTrue(Syntax::isValidPath($path), 'encodePath() produced an invalid path: ' . $raw);
            self::assertTrue(Syntax::isValidQuery($query), 'encodeQuery() produced an invalid query: ' . $raw);
            self::assertTrue(
                Syntax::isValidFragment($fragment),
                'encodeFragment() produced an invalid fragment: ' . $raw,
            );
            self::assertSame(
                $encoder->normalizeEncoding($path),
                $encoder->normalizeEncoding($encoder->normalizeEncoding($path)),
            );
        }
    }

    public function testQueryParametersSurviveSerialization(): void
    {
        foreach (self::parsed() as $components) {
            $query = $components->toQuery();
            $reparsed = URLQuery::fromString($query->toString());

            self::assertSame(
                $query->pairs(),
                $reparsed->pairs(),
                'Query pairs changed after serialization: ' . $components,
            );
            self::assertSame(
                $query->toArray(),
                URLQuery::fromArray($query->toArray())->toArray(),
                'fromArray(toArray()) changed the parameters: ' . $components,
            );
        }
    }

    public function testSignedUrlsVerifyAndEveryParameterChangeIsDetected(): void
    {
        $signatures = new SignatureManager(str_repeat('k', 32));

        foreach (array_slice(self::parsed(), 0, 800) as $components) {
            if ($components->scheme() === null || $components->host() === null || $components->host() === '') {
                continue;
            }

            try {
                $signed = $signatures->sign($components);
            } catch (URLException) {
                continue;
            }

            self::assertTrue($signatures->verify($signed), 'A freshly signed URL does not verify: ' . $components);
            self::assertTrue(
                $signatures->verify((new Normalizer())->normalize($signed)),
                'The normalized form of a signed URL must verify: ' . $signed,
            );
            self::assertFalse(
                $signatures->verify($signed->withQuery($signed->toQuery()->add('tampered', '1'))),
                'An added parameter was not detected: ' . $signed,
            );
        }
    }

    public function testExtractionNeverThrowsAndOnlyReturnsValidUrls(): void
    {
        $extraction = new ExtractionManager();
        $parser = new Parser();
        $text = implode(' (', self::urls()) . ' ' . "\xC3\x28" . implode('. ', array_slice(self::urls(), 0, 200));

        foreach ($extraction->extractAll($text, ['*']) as $url) {
            self::assertNotNull($parser->tryParse($url), 'Extracted an invalid URL: ' . $url);
        }

        self::assertIsString($extraction->removeURLs($text));
    }
}
