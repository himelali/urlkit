<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class URLComponentsTest extends TestCase
{
    public function testAccessors(): void
    {
        $url = URLComponents::fromString('https://john:secret@example.com:8443/a/b.html?x=1#top');

        self::assertSame('https', $url->scheme());
        self::assertSame('john', $url->username());
        self::assertSame('secret', $url->password());
        self::assertSame('john:secret', $url->userInfo());
        self::assertSame('example.com', $url->host());
        self::assertSame(8443, $url->port());
        self::assertSame(8443, $url->effectivePort());
        self::assertSame('john:secret@example.com:8443', $url->authority());
        self::assertSame('/a/b.html', $url->path());
        self::assertSame('x=1', $url->query());
        self::assertSame('top', $url->fragment());
        self::assertTrue($url->hasScheme());
        self::assertTrue($url->hasAuthority());
        self::assertTrue($url->hasCredentials());
        self::assertTrue($url->hasPort());
        self::assertTrue($url->hasQuery());
        self::assertTrue($url->hasFragment());
    }

    public function testAbsentComponents(): void
    {
        $url = URLComponents::fromString('/path');

        self::assertNull($url->scheme());
        self::assertNull($url->host());
        self::assertNull($url->authority());
        self::assertNull($url->userInfo());
        self::assertNull($url->port());
        self::assertNull($url->effectivePort());
        self::assertFalse($url->hasQuery());
        self::assertFalse($url->hasFragment());
        self::assertFalse($url->hasCredentials());
        self::assertNull($url->origin());
        self::assertNull($url->domain());
    }

    public function testEffectivePortUsesSchemeDefault(): void
    {
        self::assertSame(443, URLComponents::fromString('HTTPS://example.com')->effectivePort());
        self::assertSame(80, URLComponents::fromString('http://example.com')->effectivePort());
        self::assertSame(443, URLComponents::fromString('wss://example.com')->effectivePort());
        self::assertSame(21, URLComponents::fromString('ftp://example.com')->effectivePort());
        self::assertNull(URLComponents::fromString('myapp://example.com')->effectivePort());
    }

    public function testAbsoluteRelativeAndProtocolRelative(): void
    {
        self::assertTrue(URLComponents::fromString('https://example.com')->isAbsolute());
        self::assertFalse(URLComponents::fromString('https://example.com')->isRelative());
        self::assertTrue(URLComponents::fromString('/a')->isRelative());
        self::assertTrue(URLComponents::fromString('//example.com/a')->isProtocolRelative());
        self::assertFalse(URLComponents::fromString('/a')->isProtocolRelative());
    }

    public function testWithMethodsAreImmutable(): void
    {
        $original = URLComponents::fromString('https://example.com/a?x=1#f');

        $changed = $original
            ->withScheme('http')
            ->withHost('shop.example.com')
            ->withPort(8080)
            ->withPath('/b')
            ->withQuery('y=2')
            ->withFragment('g')
            ->withUserInfo('u', 'p');

        self::assertSame('https://example.com/a?x=1#f', $original->toString());
        self::assertSame('http://u:p@shop.example.com:8080/b?y=2#g', $changed->toString());
    }

    public function testWithoutMethods(): void
    {
        $url = URLComponents::fromString('https://u:p@example.com:8080/a?x=1#f');

        self::assertSame('https://example.com:8080/a?x=1#f', $url->withoutCredentials()->toString());
        self::assertSame('https://u:p@example.com/a?x=1#f', $url->withoutPort()->toString());
        self::assertSame('https://u:p@example.com:8080/a#f', $url->withoutQuery()->toString());
        self::assertSame('https://u:p@example.com:8080/a?x=1', $url->withoutFragment()->toString());
    }

    public function testWithHostMakesRelativePathAbsolute(): void
    {
        self::assertSame(
            'https://example.com/a/b',
            URLComponents::fromString('a/b')->withScheme('https')->withHost('example.com')->toString(),
        );
    }

    public function testWithPathMakesPathAbsoluteWhenThereIsAHost(): void
    {
        self::assertSame(
            'https://example.com/api/v1',
            URLComponents::fromString('https://example.com')->withPath('api/v1')->toString(),
        );
        self::assertSame('api/v1', URLComponents::fromString('/x')->withPath('api/v1')->toString());
    }

    public function testWithPathNeverCreatesAnAmbiguousUrl(): void
    {
        $noHost = URLComponents::fromString('/a');
        $withPath = $noHost->withPath('//evil.com/x');

        self::assertNull($withPath->host(), 'A path cannot turn into an authority.');
        self::assertSame('/.//evil.com/x', $withPath->toString());
        self::assertNull(URLComponents::fromString($withPath->toString())->host());

        $colon = $noHost->withPath('a:b');
        self::assertNull($colon->scheme(), 'A path cannot turn into a scheme.');
        self::assertSame('./a:b', $colon->toString());

        self::assertSame(
            'mailto:a:b',
            URLComponents::fromString('mailto:x')->withPath('a:b')->toString(),
            'With a scheme, ":" is fine.',
        );
    }

    public function testRemovingTheHostKeepsThePathUnambiguous(): void
    {
        $url = URLComponents::fromString('foo://example.com//double')->withHost(null);

        self::assertSame('foo:/.//double', $url->toString());
        self::assertNull(URLComponents::fromString($url->toString())->host());
    }

    public function testRemovingTheHostRemovesTheWholeAuthority(): void
    {
        $url = URLComponents::fromString('https://u:p@example.com:8080/a')->withHost(null);

        self::assertSame('https:/a', $url->toString());
        self::assertNull($url->username());
        self::assertNull($url->port());
    }

    public function testWithQueryAcceptsUrlQuery(): void
    {
        $url = URLComponents::fromString('https://example.com/');

        self::assertSame('https://example.com/?a=1', $url->withQuery(URLQuery::fromArray(['a' => 1]))->toString());
        self::assertSame('https://example.com/', $url->withQuery(URLQuery::empty())->toString());
    }

    public function testSchemeCanBeSetBeforeHost(): void
    {
        $url = (new URLComponents())->withScheme('https')->withHost('example.com')->withPath('/x');

        self::assertSame('https://example.com/x', $url->toString());
    }

    /**
     * @return iterable<string, array{callable(): URLComponents}>
     */
    public static function invalidCombinations(): iterable
    {
        yield 'port without host' => [static fn () => new URLComponents(port: 80)];
        yield 'credentials without host' => [static fn () => new URLComponents(path: '/x', user: 'u')];
        yield 'password without username' => [static fn () => new URLComponents(host: 'example.com', pass: 'p')];
        yield 'port out of range' => [static fn () => new URLComponents(host: 'example.com', port: 70000)];
        yield 'negative port' => [static fn () => new URLComponents(host: 'example.com', port: -1)];
        yield 'relative path with host' => [static fn () => new URLComponents(host: 'example.com', path: 'a')];
        yield 'double slash path without host' => [static fn () => new URLComponents(path: '//evil.com')];
        yield 'colon in first relative segment' => [static fn () => new URLComponents(path: 'a:b')];
        yield 'unencoded space in path' => [static fn () => new URLComponents(path: '/a b')];
        yield 'hash in query' => [static fn () => new URLComponents(query: 'a#b')];
        yield 'hash in fragment' => [static fn () => new URLComponents(fragment: 'a#b')];
        yield 'invalid host' => [static fn () => new URLComponents(host: 'exa mple.com')];
        yield 'colon in username' => [static fn () => new URLComponents(host: 'example.com', user: 'a:b')];
        yield 'at sign in password' => [static fn () => new URLComponents(host: 'example.com', user: 'a', pass: 'b@c')];
        yield 'with port on relative url' => [static fn () => URLComponents::fromString('/a')->withPort(80)];
        yield 'with credentials on relative url' => [
            static fn () => URLComponents::fromString('/a')->withUserInfo('u'),
        ];
    }

    /**
     * @param callable(): URLComponents $factory
     */
    #[DataProvider('invalidCombinations')]
    public function testRejectsInvalidCombinations(callable $factory): void
    {
        $this->expectException(InvalidURLException::class);

        $factory();
    }

    public function testRejectsMalformedScheme(): void
    {
        $this->expectException(InvalidSchemeException::class);

        new URLComponents(scheme: '1http', host: 'example.com');
    }

    public function testPasswordIsNotLeakedInExceptionMessage(): void
    {
        try {
            new URLComponents(host: 'example.com', user: 'a', pass: 'top secret');
            self::fail('Expected an exception.');
        } catch (InvalidURLException $e) {
            self::assertStringNotContainsString('top secret', $e->getMessage());
        }
    }

    public function testFromReturnsInstancesUnchangedAndParsesStrings(): void
    {
        $url = URLComponents::fromString('https://example.com/a');

        self::assertSame($url, URLComponents::from($url));
        self::assertSame('/b', URLComponents::from('https://example.com/b')->path());
        self::assertSame('/c', URLComponents::from(new class () implements \Stringable {
            public function __toString(): string
            {
                return '/c';
            }
        })->path());

        $this->expectException(InvalidURLException::class);
        URLComponents::from('https://exa mple.com');
    }

    public function testFromArrayAcceptsParseUrlOutput(): void
    {
        $url = 'https://u:p@example.com:8080/a?x=1#f';
        $parts = parse_url($url);
        self::assertIsArray($parts);

        self::assertSame($url, URLComponents::fromArray($parts)->toString());
    }

    public function testFromArrayAcceptsNumericStringPort(): void
    {
        self::assertSame(8080, URLComponents::fromArray(['host' => 'example.com', 'port' => '8080'])->port());
    }

    public function testFromArrayRejectsInvalidTypes(): void
    {
        $this->expectException(InvalidURLException::class);

        URLComponents::fromArray(['host' => ['example.com']]);
    }

    public function testToArrayUsesParseUrlKeys(): void
    {
        self::assertSame(
            [
                'scheme' => 'https',
                'user' => null,
                'pass' => null,
                'host' => 'example.com',
                'port' => null,
                'path' => '/',
                'query' => 'a=1',
                'fragment' => null,
            ],
            URLComponents::fromString('https://example.com/?a=1')->toArray(),
        );
    }

    public function testEqualsIsExact(): void
    {
        $a = URLComponents::fromString('https://example.com/a');

        self::assertTrue($a->equals(URLComponents::fromString('https://example.com/a')));
        self::assertFalse($a->equals(URLComponents::fromString('https://EXAMPLE.com/a')));
        self::assertFalse($a->equals(URLComponents::fromString('https://example.com/a?')));
    }

    public function testStringAndJsonSerialization(): void
    {
        $url = URLComponents::fromString('https://example.com/a?b=1');

        self::assertSame('https://example.com/a?b=1', (string) $url);
        self::assertSame('"https:\/\/example.com\/a?b=1"', json_encode($url));
    }

    public function testDerivedValueObjects(): void
    {
        $url = URLComponents::fromString('https://Example.com:443/a/b?x=1&y=2');

        self::assertSame(['a', 'b'], $url->toPath()->segments());
        self::assertSame(['x' => '1', 'y' => '2'], $url->toQuery()->toArray());
        self::assertSame('example.com', $url->domain()?->normalized());
        self::assertSame('https://example.com', $url->origin()?->toString());
    }
}
