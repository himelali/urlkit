<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Builder;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuilderTest extends TestCase
{
    private const RFC_BASE = 'http://a/b/c/d;p?q';

    private Builder $builder;

    protected function setUp(): void
    {
        $this->builder = new Builder();
    }

    /**
     * RFC 3986 section 5.4.1 (normal) and 5.4.2 (abnormal) examples.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function rfcExamples(): iterable
    {
        $examples = [
            // 5.4.1 Normal examples
            'g:h' => 'g:h',
            'g' => 'http://a/b/c/g',
            './g' => 'http://a/b/c/g',
            'g/' => 'http://a/b/c/g/',
            '/g' => 'http://a/g',
            '//g' => 'http://g',
            '?y' => 'http://a/b/c/d;p?y',
            'g?y' => 'http://a/b/c/g?y',
            '#s' => 'http://a/b/c/d;p?q#s',
            'g#s' => 'http://a/b/c/g#s',
            'g?y#s' => 'http://a/b/c/g?y#s',
            ';x' => 'http://a/b/c/;x',
            'g;x' => 'http://a/b/c/g;x',
            'g;x?y#s' => 'http://a/b/c/g;x?y#s',
            '' => 'http://a/b/c/d;p?q',
            '.' => 'http://a/b/c/',
            './' => 'http://a/b/c/',
            '..' => 'http://a/b/',
            '../' => 'http://a/b/',
            '../g' => 'http://a/b/g',
            '../..' => 'http://a/',
            '../../' => 'http://a/',
            '../../g' => 'http://a/g',
            // 5.4.2 Abnormal examples
            '../../../g' => 'http://a/g',
            '../../../../g' => 'http://a/g',
            '/./g' => 'http://a/g',
            '/../g' => 'http://a/g',
            'g.' => 'http://a/b/c/g.',
            '.g' => 'http://a/b/c/.g',
            'g..' => 'http://a/b/c/g..',
            '..g' => 'http://a/b/c/..g',
            './../g' => 'http://a/b/g',
            './g/.' => 'http://a/b/c/g/',
            'g/./h' => 'http://a/b/c/g/h',
            'g/../h' => 'http://a/b/c/h',
            'g;x=1/./y' => 'http://a/b/c/g;x=1/y',
            'g;x=1/../y' => 'http://a/b/c/y',
            'g?y/./x' => 'http://a/b/c/g?y/./x',
            'g?y/../x' => 'http://a/b/c/g?y/../x',
            'g#s/./x' => 'http://a/b/c/g#s/./x',
            'g#s/../x' => 'http://a/b/c/g#s/../x',
        ];

        foreach ($examples as $reference => $expected) {
            yield '"' . $reference . '"' => [(string) $reference, $expected];
        }
    }

    #[DataProvider('rfcExamples')]
    public function testResolveFollowsRfc3986(string $reference, string $expected): void
    {
        self::assertSame($expected, $this->builder->resolve(self::RFC_BASE, $reference)->toString());
    }

    #[DataProvider('rfcExamples')]
    public function testRelativeIsTheInverseOfResolve(string $reference, string $target): void
    {
        $relative = $this->builder->relative($target, self::RFC_BASE);

        self::assertSame(
            $target,
            $this->builder->resolve(self::RFC_BASE, $relative)->toString(),
            'via "' . $relative . '"',
        );
    }

    public function testRfcStrictSchemeOnlyReferenceIsRejected(): void
    {
        // RFC 3986 5.4.2 lists "http:g"; URLKit rejects http URLs without a host (documented).
        $this->expectException(InvalidURLException::class);

        $this->builder->resolve(self::RFC_BASE, 'http:g');
    }

    public function testResolveRequiresAbsoluteBase(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->builder->resolve('/relative/base', 'x');
    }

    public function testResolveWithEmptyBasePath(): void
    {
        self::assertSame('https://example.com/a', $this->builder->resolve('https://example.com', 'a')->toString());
        self::assertSame('https://example.com?x', $this->builder->resolve('https://example.com', '?x')->toString());
    }

    public function testResolveNonHierarchicalBase(): void
    {
        self::assertSame(
            'mailto:b@example.com',
            $this->builder->resolve('mailto:a@example.com', 'b@example.com')->toString(),
        );
    }

    public function testResolveNeverProducesAPathThatLooksLikeAnAuthority(): void
    {
        $resolved = $this->builder->resolve('foo:/a/b', '..//evil.com');

        self::assertNull($resolved->host());
        self::assertSame('foo:/.//evil.com', $resolved->toString());
    }

    public function testResolveAcceptsComponents(): void
    {
        $base = URLComponents::fromString('https://example.com/docs/');

        self::assertSame(
            'https://example.com/docs/intro',
            $this->builder->resolve($base, URLComponents::fromString('intro'))->toString(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function relatives(): iterable
    {
        yield 'sibling' => ['https://example.com/a/b/c', 'https://example.com/a/b/d', 'c'];
        yield 'parent directory' => ['https://example.com/a/x', 'https://example.com/a/b/c', '../x'];
        yield 'same document fragment' => ['https://example.com/a?q#top', 'https://example.com/a?q', '#top'];
        yield 'same document' => ['https://example.com/a?q', 'https://example.com/a?q#old', ''];
        yield 'different query' => ['https://example.com/a?y', 'https://example.com/a?x', 'a?y'];
        yield 'query removed' => ['https://example.com/a', 'https://example.com/a?x', 'a'];
        yield 'directory itself' => ['https://example.com/a/', 'https://example.com/a/b', './'];
        yield 'colon in first segment' => ['https://example.com/x:y', 'https://example.com/a', './x:y'];
        yield 'empty segment' => ['https://example.com/a//b', 'https://example.com/a/', './/b'];
        yield 'different host' => ['https://cdn.example.com/x', 'https://example.com/a', '//cdn.example.com/x'];
        yield 'different port' => ['https://example.com:8443/x', 'https://example.com/a', '//example.com:8443/x'];
        yield 'explicit default port is compared exactly' => [
            'https://example.com:443/x',
            'https://example.com/a',
            '//example.com:443/x',
        ];
        yield 'host case is compared exactly' => ['https://EXAMPLE.com/x', 'https://example.com/a', '//EXAMPLE.com/x'];
        yield 'scheme case is compared exactly' => [
            'HTTPS://example.com/x',
            'https://example.com/a',
            'HTTPS://example.com/x',
        ];
        yield 'different scheme' => ['http://example.com/x', 'https://example.com/a', 'http://example.com/x'];
        yield 'empty target path' => ['https://example.com', 'https://example.com/a', '//example.com'];
        yield 'relative target unchanged' => ['../x', 'https://example.com/a', '../x'];
    }

    #[DataProvider('relatives')]
    public function testRelative(string $target, string $base, string $expected): void
    {
        $relative = $this->builder->relative($target, $base);

        self::assertSame($expected, $relative->toString());

        if (parse_url($target, PHP_URL_SCHEME) !== null) {
            self::assertSame($target, $this->builder->resolve($base, $relative)->toString());
        }
    }

    public function testRelativeOfNormalizedUrlsTreatsEquivalentAuthoritiesAsSame(): void
    {
        $normalizer = new Normalizer();

        $relative = $this->builder->relative(
            $normalizer->normalize('https://EXAMPLE.com:443/x'),
            $normalizer->normalize('https://example.com/a'),
        );

        self::assertSame('x', $relative->toString());
    }

    public function testJoin(): void
    {
        self::assertSame(
            'https://example.com/api/users/42',
            $this->builder->join('https://example.com/api', 'users', 42)->toString(),
        );
        self::assertSame(
            'https://example.com/api/users?x=1#f',
            $this->builder->join('https://example.com/api/?x=1#f', '/users')->toString(),
        );
        self::assertSame(
            'https://example.com/my%20docs/a',
            $this->builder->join('https://example.com', 'my docs', 'a')->toString(),
        );
        self::assertSame('https://example.com/a', $this->builder->join('https://example.com/a')->toString());
    }

    public function testPlainInputSetters(): void
    {
        $b = $this->builder;
        $url = 'https://example.com/a?x=1#f';

        self::assertSame('http://example.com/a?x=1#f', $b->withScheme($url, 'http')->toString());
        self::assertSame('https://bücher.de/a?x=1#f', $b->withHost($url, 'bücher.de')->toString());
        self::assertSame('https://example.com:8080/a?x=1#f', $b->withPort($url, 8080)->toString());
        self::assertSame('https://example.com/my%20file%E2%9C%93?x=1#f', $b->withPath($url, '/my file✓')->toString());
        self::assertSame(
            'https://example.com/a%20b?x=1#f',
            $b->withPath($url, 'a%20b')->toString(),
            'Existing escapes are not double-encoded.',
        );
        self::assertSame(
            'https://example.com/a?page=2&q=a%26b#f',
            $b->withQuery($url, ['page' => 2, 'q' => 'a&b'])->toString(),
        );
        self::assertSame('https://example.com/a?q=a%20b#f', $b->withQuery($url, '?q=a b')->toString());
        self::assertSame('https://example.com/a#f', $b->withQuery($url, [])->toString());
        self::assertSame('https://example.com/a#f', $b->withQuery($url, null)->toString());
        self::assertSame('https://example.com/a?x=1#part%202', $b->withFragment($url, '#part 2')->toString());
        self::assertSame('https://example.com/a?x=1#', $b->withFragment($url, '')->toString());
        self::assertSame('https://example.com/a?x=1', $b->withFragment($url, null)->toString());
        self::assertSame(
            'https://john%40x.com:p%40ss:w@example.com/a?x=1#f',
            $b->withCredentials($url, 'john@x.com', 'p@ss:w')->toString(),
        );
        self::assertSame('https://john@example.com/a?x=1#f', $b->withCredentials($url, 'john')->toString());
        self::assertSame(
            'https://example.com/a',
            $b->withCredentials('https://u:p@example.com/a', null, 'ignored')->toString(),
        );
        self::assertSame('https:/a?x=1#f', $b->withHost($url, null)->toString());
    }

    public function testPlainInputSettersRejectInvalidValues(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->builder->withHost('https://example.com', 'exa mple.com');
    }

    public function testBuild(): void
    {
        $url = $this->builder->build([
            'scheme' => 'https',
            'username' => 'john:doe',
            'password' => 'p@ss',
            'host' => 'example.com',
            'port' => '8443',
            'path' => '/my files/report.pdf',
            'query' => ['page' => 2, 'q' => 'a&b'],
            'fragment' => 'section 1',
        ]);

        self::assertSame(
            'https://john%3Adoe:p%40ss@example.com:8443/my%20files/report.pdf?page=2&q=a%26b#section%201',
            $url->toString(),
        );
    }

    public function testBuildIsIdempotentForEncodedInput(): void
    {
        $url = $this->builder->build(
            ['scheme' => 'https', 'host' => 'example.com', 'path' => '/a%20b', 'query' => '?x=%20'],
        );

        self::assertSame('https://example.com/a%20b?x=%20', $url->toString());
    }

    public function testBuildWithPathSegments(): void
    {
        self::assertSame(
            'https://example.com/a/b%2Fc',
            $this->builder->build(['scheme' => 'https', 'host' => 'example.com', 'path' => ['a', 'b/c']])->toString(),
        );
        self::assertSame('a/1', $this->builder->build(['path' => ['a', 1]])->toString());
    }

    public function testBuildWithEmptyQueryArrayHasNoQuery(): void
    {
        self::assertSame(
            'https://example.com',
            $this->builder->build(['scheme' => 'https', 'host' => 'example.com', 'query' => []])->toString(),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidParts(): iterable
    {
        yield 'unknown key' => [['hots' => 'example.com']];
        yield 'non-string host' => [['host' => ['x']]];
        yield 'non-numeric port' => [['host' => 'example.com', 'port' => 'http']];
        yield 'float port' => [['host' => 'example.com', 'port' => 80.5]];
        yield 'invalid path type' => [['path' => 42]];
        yield 'invalid segment type' => [['path' => [['nested']]]];
        yield 'invalid query type' => [['query' => 42]];
    }

    /**
     * @param array<string, mixed> $parts
     */
    #[DataProvider('invalidParts')]
    public function testBuildRejectsInvalidParts(array $parts): void
    {
        $this->expectException(URLException::class);

        $this->builder->build($parts);
    }

    public function testBuildRejectsInvalidHost(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->builder->build(['scheme' => 'https', 'host' => 'exa mple.com']);
    }
}
