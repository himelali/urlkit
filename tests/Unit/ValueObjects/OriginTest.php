<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\Origin;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class OriginTest extends TestCase
{
    public function testNormalizesSchemeHostAndPort(): void
    {
        $origin = Origin::fromString('HTTPS://User:pw@Example.COM:443/path?q#f');

        self::assertNotNull($origin);
        self::assertSame('https', $origin->scheme());
        self::assertSame('example.com', $origin->host());
        self::assertSame(443, $origin->port());
        self::assertTrue($origin->isDefaultPort());
        self::assertSame('https://example.com', $origin->toString());
    }

    public function testFromComponents(): void
    {
        $origin = Origin::fromComponents(URLComponents::fromString('wss://Chat.Example.com:9000/socket'));

        self::assertNotNull($origin);
        self::assertSame('wss://chat.example.com:9000', $origin->toString());
        self::assertNull(Origin::fromComponents(URLComponents::fromString('/relative')));
    }

    public function testNonDefaultPortIsShown(): void
    {
        $origin = new Origin('http', 'localhost', 8080);

        self::assertSame('http://localhost:8080', (string) $origin);
        self::assertFalse($origin->isDefaultPort());
        self::assertSame('"http:\/\/localhost:8080"', json_encode($origin));
    }

    public function testUnknownSchemeWithoutPort(): void
    {
        $origin = new Origin('myapp', 'open');

        self::assertNull($origin->port());
        self::assertSame('myapp://open', $origin->toString());
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function comparisons(): iterable
    {
        yield 'identical' => ['https://example.com/a', 'https://example.com/b?x', true];
        yield 'default port explicit' => ['https://example.com', 'https://example.com:443', true];
        yield 'case' => ['HTTPS://EXAMPLE.com', 'https://example.COM', true];
        yield 'trailing dot' => ['https://example.com./', 'https://example.com/', true];
        yield 'credentials ignored' => ['https://a:b@example.com', 'https://example.com', true];
        yield 'ipv6 notation' => ['http://[2001:DB8::0:1]', 'http://[2001:db8::1]', true];
        yield 'different scheme' => ['http://example.com', 'https://example.com', false];
        yield 'different port' => ['https://example.com', 'https://example.com:8443', false];
        yield 'different host' => ['https://example.com', 'https://www.example.com', false];
        yield 'http on 443 is not https' => ['http://example.com:443', 'https://example.com', false];
    }

    #[DataProvider('comparisons')]
    public function testEquals(string $a, string $b, bool $expected): void
    {
        $first = Origin::fromString($a);
        $second = Origin::fromString($b);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame($expected, $first->equals($second));
    }

    #[RequiresPhpExtension('intl')]
    public function testInternationalizedHostsAreComparedInAsciiForm(): void
    {
        $unicode = Origin::fromString('https://bücher.de');
        $ascii = Origin::fromString('https://xn--bcher-kva.de');

        self::assertNotNull($unicode);
        self::assertNotNull($ascii);
        self::assertTrue($unicode->equals($ascii));
        self::assertSame('https://xn--bcher-kva.de', $unicode->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withoutOrigin(): iterable
    {
        yield 'relative' => ['/path'];
        yield 'protocol relative' => ['//example.com/path'];
        yield 'mailto' => ['mailto:a@example.com'];
        yield 'file with empty host' => ['file:///etc/hosts'];
    }

    #[DataProvider('withoutOrigin')]
    public function testUrlsWithoutOrigin(string $url): void
    {
        self::assertNull(Origin::fromString($url));
    }

    public function testRejectsInvalidInput(): void
    {
        $this->expectException(InvalidSchemeException::class);
        new Origin('1http', 'example.com');
    }

    public function testRejectsEmptyHost(): void
    {
        $this->expectException(InvalidURLException::class);
        new Origin('https', '');
    }

    public function testRejectsInvalidPort(): void
    {
        $this->expectException(InvalidURLException::class);
        new Origin('https', 'example.com', 70000);
    }
}
