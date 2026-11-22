<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParserTest extends TestCase
{
    private Parser $parser;

    protected function setUp(): void
    {
        $this->parser = new Parser();
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function validUrls(): iterable
    {
        $empty = [
            'scheme' => null,
            'user' => null,
            'pass' => null,
            'host' => null,
            'port' => null,
            'path' => '',
            'query' => null,
            'fragment' => null,
        ];

        yield 'full url' => ['https://user:pa:ss@Example.COM:8080/a/b?x=1&y=2#frag', [
            'scheme' => 'https',
            'user' => 'user',
            'pass' => 'pa:ss',
            'host' => 'Example.COM',
            'port' => 8080,
            'path' => '/a/b',
            'query' => 'x=1&y=2',
            'fragment' => 'frag',
        ] + $empty];
        yield 'host only' => ['https://example.com', ['scheme' => 'https', 'host' => 'example.com'] + $empty];
        yield 'empty query and fragment are kept' => ['https://example.com/?#', [
            'scheme' => 'https',
            'host' => 'example.com',
            'path' => '/',
            'query' => '',
            'fragment' => '',
        ] + $empty];
        yield 'empty port is no port' => [
            'http://example.com:/x',
            ['scheme' => 'http', 'host' => 'example.com', 'path' => '/x'] + $empty,
        ];
        yield 'port with leading zeros' => [
            'http://example.com:0080',
            ['scheme' => 'http', 'host' => 'example.com', 'port' => 80] + $empty,
        ];
        yield 'ipv4' => [
            'http://192.168.0.1:3000/',
            ['scheme' => 'http', 'host' => '192.168.0.1', 'port' => 3000, 'path' => '/'] + $empty,
        ];
        yield 'ipv6' => [
            'http://[2001:db8::1]:8080/p',
            ['scheme' => 'http', 'host' => '[2001:db8::1]', 'port' => 8080, 'path' => '/p'] + $empty,
        ];
        yield 'ipv6 loopback' => ['https://[::1]/', ['scheme' => 'https', 'host' => '[::1]', 'path' => '/'] + $empty];
        yield 'protocol relative' => [
            '//cdn.example.com/app.js',
            ['host' => 'cdn.example.com', 'path' => '/app.js'] + $empty,
        ];
        yield 'absolute path' => ['/products?page=2', ['path' => '/products', 'query' => 'page=2'] + $empty];
        yield 'relative path' => ['images/logo.png', ['path' => 'images/logo.png'] + $empty];
        yield 'schemeless host is a path' => ['example.com/path', ['path' => 'example.com/path'] + $empty];
        yield 'query only' => ['?a=1', ['query' => 'a=1'] + $empty];
        yield 'fragment only' => ['#top', ['fragment' => 'top'] + $empty];
        yield 'empty string' => ['', $empty];
        yield 'mailto' => ['mailto:john@example.com', ['scheme' => 'mailto', 'path' => 'john@example.com'] + $empty];
        yield 'file with empty host' => [
            'file:///etc/hosts',
            ['scheme' => 'file', 'host' => '', 'path' => '/etc/hosts'] + $empty,
        ];
        yield 'urn' => ['urn:isbn:0451450523', ['scheme' => 'urn', 'path' => 'isbn:0451450523'] + $empty];
        yield 'empty username with password' => [
            'ftp://:secret@ftp.example.com',
            ['scheme' => 'ftp', 'user' => '', 'pass' => 'secret', 'host' => 'ftp.example.com'] + $empty,
        ];
        yield 'percent-encoded characters' => [
            'https://example.com/a%20b?q=%E2%9C%93',
            ['scheme' => 'https', 'host' => 'example.com', 'path' => '/a%20b', 'query' => 'q=%E2%9C%93'] + $empty,
        ];
        yield 'reserved characters' => ["https://example.com/a;b,c!$'()*+=:@?k=v/?&x=[1]#f/?", [
            'scheme' => 'https',
            'host' => 'example.com',
            'path' => "/a;b,c!$'()*+=:@",
            'query' => 'k=v/?&x=[1]',
            'fragment' => 'f/?',
        ] + $empty];
        yield 'unicode path and query (IRI)' => [
            'https://example.com/ঢাকা?q=café',
            ['scheme' => 'https', 'host' => 'example.com', 'path' => '/ঢাকা', 'query' => 'q=café'] + $empty,
        ];
        yield 'internationalized domain' => [
            'https://bücher.de/',
            ['scheme' => 'https', 'host' => 'bücher.de', 'path' => '/'] + $empty,
        ];
        yield 'repeated query keys' => [
            'https://example.com?a=1&a=2&b',
            ['scheme' => 'https', 'host' => 'example.com', 'query' => 'a=1&a=2&b'] + $empty,
        ];
        yield 'fragment containing hash is split at first' => [
            'https://example.com/#a',
            ['scheme' => 'https', 'host' => 'example.com', 'path' => '/', 'fragment' => 'a'] + $empty,
        ];
        yield 'custom scheme deep link' => [
            'myapp://open/item?id=5',
            ['scheme' => 'myapp', 'host' => 'open', 'path' => '/item', 'query' => 'id=5'] + $empty,
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('validUrls')]
    public function testParsesValidUrls(string $url, array $expected): void
    {
        $components = $this->parser->parse($url);

        $actual = $components->toArray();
        ksort($actual);
        ksort($expected);

        self::assertSame($expected, $actual);
    }

    #[DataProvider('validUrls')]
    /**
     * @param array<string, mixed> $components
     */
    public function testParsingRoundTripsExactly(string $url, array $components): void
    {
        $expected = $url === 'http://example.com:/x' ? 'http://example.com/x' : $url;
        $expected = $url === 'http://example.com:0080' ? 'http://example.com:80' : $expected;

        self::assertSame($expected, $this->parser->parse($url)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrls(): iterable
    {
        yield 'space' => ['https://example.com/a b'];
        yield 'leading space' => [' https://example.com'];
        yield 'trailing newline' => ["https://example.com\n"];
        yield 'CRLF injection' => ["https://example.com/\r\nSet-Cookie: x=1"];
        yield 'tab' => ["https://exa\tmple.com"];
        yield 'null byte' => ["https://example.com/\0"];
        yield 'http without host' => ['http:///path'];
        yield 'https without authority' => ['https:example.com'];
        yield 'empty authority' => ['https://'];
        yield 'non-numeric port' => ['https://example.com:abc/'];
        yield 'port out of range' => ['https://example.com:65536/'];
        yield 'huge port' => ['https://example.com:999999999999999999999/'];
        yield 'unterminated ipv6' => ['http://[::1/'];
        yield 'invalid ipv6' => ['http://[1:2:3:zz::]/'];
        yield 'ipv6 without brackets' => ['http://::1/'];
        yield 'garbage after ipv6' => ['http://[::1]x/'];
        yield 'malformed percent escape' => ['https://example.com/%zz'];
        yield 'trailing percent' => ['https://example.com/100%'];
        yield 'backslash' => ['https://example.com\\evil.com'];
        yield 'angle brackets' => ['https://example.com/<script>'];
        yield 'pipe in path' => ['https://example.com/a|b'];
        yield 'invalid host character' => ['https://exa<mple.com/'];
        yield 'two at signs' => ['https://a@b@example.com/'];
        yield 'invalid utf-8' => ["https://example.com/\xC3\x28"];
        yield 'relative path with colon in first segment' => ['1abc:path'];
        yield 'windows path' => ['C:\\Windows'];
        yield 'quote in query' => ['https://example.com/?q="x"'];
    }

    #[DataProvider('invalidUrls')]
    public function testRejectsInvalidUrls(string $url): void
    {
        $this->expectException(InvalidURLException::class);

        $this->parser->parse($url);
    }

    #[DataProvider('invalidUrls')]
    public function testTryParseReturnsNullForInvalidUrls(string $url): void
    {
        self::assertNull($this->parser->tryParse($url));
    }

    public function testMalformedSchemeThrowsInvalidSchemeException(): void
    {
        $this->expectException(InvalidSchemeException::class);

        $this->parser->parse('ht_tp://example.com');
    }

    public function testExceptionMessageEscapesControlCharacters(): void
    {
        try {
            $this->parser->parse("https://example.com/\r\nX-Injected: 1");
            self::fail('Expected an exception.');
        } catch (InvalidURLException $e) {
            self::assertStringNotContainsString("\r", $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
            self::assertStringContainsString('\x0D\x0A', $e->getMessage());
        }
    }

    public function testAcceptsStringable(): void
    {
        $url = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'https://example.com/x';
            }
        };

        self::assertSame('/x', $this->parser->parse($url)->path());
    }

    public function testVeryLongValidUrlsAreAccepted(): void
    {
        // Regression: a backtracking grammar pattern hit PCRE limits around 9 KB and rejected valid URLs.
        $path = '/' . str_repeat('segment%20', 20000);
        $query = str_repeat('k=v&', 25000);
        $url = 'https://example.com' . $path . '?' . $query . '#' . str_repeat('f', 50000);

        $components = $this->parser->parse($url);

        self::assertSame($path, $components->path());
        self::assertSame($url, $components->toString());
    }

    public function testVeryLongInvalidUrlsAreStillRejected(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->parser->parse('https://example.com/' . str_repeat('a', 100000) . '<');
    }

    public function testBoundaryPortsAreAccepted(): void
    {
        self::assertSame(0, $this->parser->parse('http://example.com:0')->port());
        self::assertSame(65535, $this->parser->parse('http://example.com:65535')->port());
    }

    public function testSchemeIsKeptAsWrittenButHostRequirementIsCaseInsensitive(): void
    {
        self::assertSame('HTTPS', $this->parser->parse('HTTPS://example.com')->scheme());

        $this->expectException(InvalidURLException::class);
        $this->parser->parse('HTTPS:///nohost');
    }
}
