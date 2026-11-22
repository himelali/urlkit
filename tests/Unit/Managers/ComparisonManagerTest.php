<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\ComparisonManager;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonManagerTest extends TestCase
{
    private ComparisonManager $comparison;

    protected function setUp(): void
    {
        $this->comparison = new ComparisonManager();
    }

    /**
     * [a, b, equals, equivalent]
     *
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function pairs(): iterable
    {
        yield 'identical' => ['https://example.com/a?b=1', 'https://example.com/a?b=1', true, true];
        yield 'host case' => ['https://EXAMPLE.com/a', 'https://example.com/a', false, true];
        yield 'scheme case' => ['HTTPS://example.com/a', 'https://example.com/a', false, true];
        yield 'default port' => ['https://example.com:443/a', 'https://example.com/a', false, true];
        yield 'empty path' => ['https://example.com', 'https://example.com/', false, true];
        yield 'dot segments' => ['https://example.com/a/./b/../c', 'https://example.com/a/c', false, true];
        yield 'escape case' => ['https://example.com/%7euser', 'https://example.com/~user', false, true];
        yield 'iri vs encoded' => ['https://example.com/café', 'https://example.com/caf%C3%A9', false, true];
        yield 'query order' => ['https://example.com/?a=1&b=2', 'https://example.com/?b=2&a=1', false, false];
        yield 'fragment' => ['https://example.com/#x', 'https://example.com/', false, false];
        yield 'trailing slash' => ['https://example.com/a/', 'https://example.com/a', false, false];
        yield 'www' => ['https://www.example.com/', 'https://example.com/', false, false];
        yield 'empty query' => ['https://example.com/?', 'https://example.com/', false, false];
        yield 'different host' => ['https://example.com/', 'https://example.org/', false, false];
        yield 'invalid' => ['https://exa mple.com', 'https://exa mple.com', false, false];
    }

    #[DataProvider('pairs')]
    public function testEqualsIsExactAndEquivalentIsNormalized(
        string $a,
        string $b,
        bool $equals,
        bool $equivalent,
    ): void {
        self::assertSame($equals, $this->comparison->equals($a, $b), 'equals');
        self::assertSame($equivalent, $this->comparison->equivalent($a, $b), 'equivalent');
        self::assertSame($equivalent, $this->comparison->equivalent($b, $a), 'equivalent is symmetric');
    }

    public function testEquivalentOptions(): void
    {
        $c = $this->comparison;

        self::assertTrue(
            $c->equivalent('https://example.com/?a=1&b=2', 'https://example.com/?b=2&a=1', ignoreQueryOrder: true),
        );
        self::assertTrue($c->equivalent('https://example.com/#x', 'https://example.com/#y', ignoreFragment: true));
        self::assertTrue($c->equivalent('HTTPS://example.com/?b=2&a=1#x', 'https://example.com/?a=1&b=2', true, true));
    }

    public function testStringTests(): void
    {
        $c = $this->comparison;
        $url = 'https://example.com/docs/intro?lang=en';

        self::assertTrue($c->contains($url, '/docs/'));
        self::assertFalse($c->contains($url, '/blog/'));
        self::assertTrue($c->startsWith($url, 'https://example.com/docs'));
        self::assertTrue($c->endsWith($url, 'lang=en'));
        self::assertFalse($c->startsWith('not a url', 'not'));
        self::assertTrue(
            $c->startsWith('https://example.com.evil.com/', 'https://example.com'),
            'Documented: startsWith() is not a security check.',
        );
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function patterns(): iterable
    {
        yield 'subdomain wildcard' => ['https://api.example.com/v1', 'https://*.example.com/**', true];
        yield 'deep path' => ['https://example.com/a/b/c?x=1', 'https://example.com/**', true];
        yield 'single segment' => ['https://example.com/users/42', 'https://example.com/users/*', true];
        yield 'single segment does not cross slash' => [
            'https://example.com/users/42/edit',
            'https://example.com/users/*',
            false,
        ];
        yield 'literal' => ['https://example.com/', 'https://example.com/', true];
        yield 'literal mismatch' => ['https://example.com/x', 'https://example.com/', false];
        yield 'regex characters are literal' => ['https://example.com/a+b', 'https://example.com/a+b', true];
        yield 'dot is literal' => ['https://exampleXcom/', 'https://example.com/', false];
        yield 'bypass via query' => ['https://evil.com/?.example.com/', 'https://*.example.com/**', false];
        yield 'bypass via question mark' => ['https://evil.com?.example.com/', 'https://*.example.com/**', false];
        yield 'bypass via fragment' => ['https://evil.com#.example.com/', 'https://*.example.com/**', false];
        yield 'bypass via userinfo' => ['https://a.example.com@evil.com/', 'https://*.example.com/**', false];
        yield 'bypass via suffix' => ['https://a.example.com.evil.com/', 'https://*.example.com/**', false];
        yield 'case sensitive' => ['https://API.Example.com/', 'https://*.example.com/**', false];
    }

    #[DataProvider('patterns')]
    public function testMatches(string $url, string $pattern, bool $expected): void
    {
        self::assertSame($expected, $this->comparison->matches($url, $pattern));
    }

    public function testMatchesAnyOfSeveralPatterns(): void
    {
        self::assertTrue($this->comparison->matches('https://b.test/', ['https://a.test/**', 'https://b.test/**']));
        self::assertFalse($this->comparison->matches('https://c.test/', ['https://a.test/**', 'https://b.test/**']));
        self::assertFalse($this->comparison->matches('https://exa mple.com', '**'));
        self::assertFalse($this->comparison->matches('https://a.test/', []));
    }

    public function testComparePath(): void
    {
        $c = $this->comparison;

        self::assertTrue($c->comparePath('https://a.com/x/./y/../z?q', 'http://b.org/x/z#f'));
        self::assertTrue($c->comparePath('https://a.com', 'https://b.com/'));
        self::assertTrue($c->comparePath('/%7Ea', '/~a'));
        self::assertFalse($c->comparePath('/a', '/a/'));
        self::assertFalse($c->comparePath('/a b', '/a b'));
    }

    public function testCompareQuery(): void
    {
        $c = $this->comparison;

        self::assertTrue($c->compareQuery('/?a=1&b=x+y', 'https://x.com/?a=1&b=x%20y'), 'Decoded values are compared.');
        self::assertFalse($c->compareQuery('/?a=1&b=2', '/?b=2&a=1'));
        self::assertTrue($c->compareQuery('/?a=1&b=2', '/?b=2&a=1', ignoreOrder: true));
        self::assertFalse($c->compareQuery('/?a=1&a=2', '/?a=2', ignoreOrder: true), 'Repeated keys count.');
        self::assertTrue($c->compareQuery('/?', '/'));
        self::assertFalse($c->compareQuery('/?flag', '/?flag='), 'A bare key differs from an empty value.');
        self::assertFalse($c->compareQuery('/a b', '/'));
    }

    public function testCompareOrigin(): void
    {
        self::assertTrue($this->comparison->compareOrigin('https://Example.com:443/a', 'https://example.com/b'));
        self::assertFalse($this->comparison->compareOrigin('https://example.com', 'http://example.com'));
        self::assertFalse($this->comparison->compareOrigin('/a', '/a'));
    }

    public function testDiff(): void
    {
        $diff = $this->comparison->diff(
            'http://user:old@example.com/a?page=1&sort=asc&x=1#top',
            'https://user:new@example.com:8443/b?page=2&x=1&filter[c]=red',
        );

        self::assertSame([
            'scheme' => ['from' => 'http', 'to' => 'https'],
            'password' => ['from' => '********', 'to' => '********'],
            'port' => ['from' => null, 'to' => 8443],
            'path' => ['from' => '/a', 'to' => '/b'],
            'query' => ['from' => 'page=1&sort=asc&x=1', 'to' => 'page=2&x=1&filter[c]=red'],
            'fragment' => ['from' => 'top', 'to' => null],
            'parameters' => [
                'added' => ['filter' => ['c' => 'red']],
                'removed' => ['sort' => 'asc'],
                'changed' => ['page' => ['from' => '1', 'to' => '2']],
            ],
        ], $diff);
        self::assertStringNotContainsString('old', (string) json_encode($diff));
    }

    public function testDiffOfIdenticalUrlsIsEmpty(): void
    {
        self::assertSame(
            [],
            $this->comparison->diff('https://example.com/a', URLComponents::fromString('https://example.com/a')),
        );
    }

    public function testDiffMasksPasswordAdditionAndRemoval(): void
    {
        self::assertSame(
            ['password' => ['from' => null, 'to' => '********']],
            $this->comparison->diff('https://u@x.com/', 'https://u:secret@x.com/'),
        );
    }

    public function testDiffThrowsForInvalidInput(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->comparison->diff('https://exa mple.com', 'https://example.com');
    }
}
