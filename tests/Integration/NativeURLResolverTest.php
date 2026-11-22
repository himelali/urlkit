<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeURLResolverTest extends TestCase
{
    private const SERVER = [
        'HTTPS' => 'on',
        'HTTP_HOST' => 'example.com',
        'SERVER_NAME' => 'example.com',
        'SERVER_PORT' => '443',
        'REQUEST_URI' => '/products/list?page=2&sort=latest',
        'SCRIPT_NAME' => '/index.php',
        'HTTP_REFERER' => 'https://google.com/search?q=x',
    ];

    public function testResolvesTheRequest(): void
    {
        $resolver = new NativeURLResolver(self::SERVER);

        self::assertSame('https://example.com/products/list', $resolver->current());
        self::assertSame('https://example.com/products/list?page=2&sort=latest', $resolver->full());
        self::assertSame('https://google.com/search?q=x', $resolver->previous());
        self::assertSame('https://example.com', $resolver->root());
    }

    public function testEmptyEnvironmentReturnsNull(): void
    {
        $resolver = new NativeURLResolver([]);

        self::assertNull($resolver->current());
        self::assertNull($resolver->full());
        self::assertNull($resolver->previous());
        self::assertNull($resolver->root());
    }

    public function testCliLikeEnvironmentReturnsNull(): void
    {
        $resolver = new NativeURLResolver(
            ['SCRIPT_NAME' => 'vendor/bin/phpunit', 'argv' => ['phpunit'], 'REQUEST_TIME' => 1],
        );

        self::assertNull($resolver->current());
        self::assertNull($resolver->root());
    }

    #[BackupGlobals(true)]
    public function testReadsSuperglobalWhenNoArrayIsGiven(): void
    {
        $_SERVER = ['HTTP_HOST' => 'live.example', 'REQUEST_URI' => '/a?b=1'];

        $resolver = new NativeURLResolver();
        self::assertSame('http://live.example/a?b=1', $resolver->full());

        $_SERVER['REQUEST_URI'] = '/changed';
        self::assertSame('http://live.example/changed', $resolver->full(), 'Server variables are read on every call.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function schemesAndPorts(): iterable
    {
        yield 'http' => [['HTTP_HOST' => 'example.com'], 'http://example.com/'];
        yield 'https off' => [['HTTPS' => 'off', 'HTTP_HOST' => 'example.com'], 'http://example.com/'];
        yield 'https 1' => [['HTTPS' => '1', 'HTTP_HOST' => 'example.com'], 'https://example.com/'];
        yield 'request scheme' => [['REQUEST_SCHEME' => 'https', 'HTTP_HOST' => 'example.com'], 'https://example.com/'];
        yield 'port 443' => [['SERVER_PORT' => '443', 'HTTP_HOST' => 'example.com'], 'https://example.com/'];
        yield 'port in host header' => [['HTTP_HOST' => 'example.com:8080'], 'http://example.com:8080/'];
        yield 'default port in host header dropped' => [['HTTP_HOST' => 'example.com:80'], 'http://example.com/'];
        yield 'server name fallback with port' => [
            ['SERVER_NAME' => 'internal.local', 'SERVER_PORT' => '8000'],
            'http://internal.local:8000/',
        ];
        yield 'ipv6 host header' => [['HTTP_HOST' => '[::1]:8080'], 'http://[::1]:8080/'];
        yield 'ipv6 server name' => [['SERVER_NAME' => '::1', 'SERVER_PORT' => '80'], 'http://[::1]/'];
        yield 'host header port wins over server port' => [
            ['HTTP_HOST' => 'example.com', 'SERVER_PORT' => '8080'],
            'http://example.com/',
        ];
    }

    /**
     * @param array<string, mixed> $server
     */
    #[DataProvider('schemesAndPorts')]
    public function testSchemeAndPortDetection(array $server, string $expected): void
    {
        self::assertSame($expected, (new NativeURLResolver($server))->full());
    }

    /**
     * Host-header injection: an invalid Host must never end up in generated URLs.
     *
     * @return iterable<string, array{string}>
     */
    public static function maliciousHosts(): iterable
    {
        yield 'path injection' => ['evil.com/x'];
        yield 'userinfo injection' => ['trusted.com@evil.com'];
        yield 'crlf' => ["example.com\r\nX-Injected: 1"];
        yield 'space' => ['exa mple.com'];
        yield 'empty port' => ['example.com:'];
        yield 'non numeric port' => ['example.com:abc'];
        yield 'port out of range' => ['example.com:99999'];
        yield 'two ports' => ['example.com:80:81'];
        yield 'invalid label' => ['-evil-.com'];
        yield 'query injection' => ['example.com?x=1'];
        yield 'fragment injection' => ['example.com#x'];
        yield 'backslash' => ['example.com\\evil.com'];
        yield 'invalid ipv6' => ['[::g]'];
    }

    #[DataProvider('maliciousHosts')]
    public function testRejectsMaliciousHostHeaders(string $host): void
    {
        $resolver = new NativeURLResolver(['HTTP_HOST' => $host, 'REQUEST_URI' => '/']);

        self::assertNull($resolver->full());
        self::assertNull($resolver->root());
    }

    public function testConfiguredRootOverridesTheHostHeader(): void
    {
        $resolver = new NativeURLResolver(
            ['HTTP_HOST' => 'evil.com', 'REQUEST_URI' => '/app/users?x=1'],
            root: 'https://example.com/app/',
        );

        self::assertSame('https://example.com/app', $resolver->root());
        self::assertSame('https://example.com/app/users?x=1', $resolver->full());
        self::assertSame('https://example.com/app/users', $resolver->current());
    }

    public function testConfiguredRootWorksWithoutRequest(): void
    {
        $resolver = new NativeURLResolver([], root: 'https://example.com');

        self::assertSame('https://example.com', $resolver->root());
        self::assertSame('https://example.com/', $resolver->full(), 'Without REQUEST_URI the request path is "/".');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRoots(): iterable
    {
        yield 'relative' => ['/app'];
        yield 'ftp' => ['ftp://example.com'];
        yield 'query' => ['https://example.com/?x=1'];
        yield 'fragment' => ['https://example.com/#x'];
        yield 'credentials' => ['https://user:pass@example.com'];
        yield 'malformed' => ['https://exa mple.com'];
    }

    #[DataProvider('invalidRoots')]
    public function testRejectsInvalidRoot(string $root): void
    {
        $this->expectException(InvalidURLException::class);

        new NativeURLResolver([], root: $root);
    }

    public function testForwardedHeadersAreIgnoredByDefault(): void
    {
        $resolver = new NativeURLResolver([
            'HTTP_HOST' => 'internal:8080',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.com',
            'HTTP_X_FORWARDED_PORT' => '443',
            'REQUEST_URI' => '/',
        ]);

        self::assertSame('http://internal:8080/', $resolver->full());
    }

    public function testTrustedForwardedHeaders(): void
    {
        $resolver = new NativeURLResolver([
            'HTTP_HOST' => 'internal:8080',
            'HTTP_X_FORWARDED_PROTO' => 'https, http',
            'HTTP_X_FORWARDED_HOST' => 'example.com, proxy.local',
            'HTTP_X_FORWARDED_PORT' => '443',
            'REQUEST_URI' => '/a',
        ], trustForwardedHeaders: true);

        self::assertSame('https://example.com/a', $resolver->full());
    }

    public function testTrustedForwardedProtoHttpOverridesHttpsVariable(): void
    {
        $resolver = new NativeURLResolver(
            ['HTTPS' => 'on', 'HTTP_HOST' => 'example.com', 'HTTP_X_FORWARDED_PROTO' => 'http'],
            trustForwardedHeaders: true,
        );

        self::assertSame('http://example.com/', $resolver->full());
    }

    public function testInvalidTrustedForwardedHostIsRejected(): void
    {
        $resolver = new NativeURLResolver(
            ['HTTP_HOST' => 'example.com', 'HTTP_X_FORWARDED_HOST' => 'evil.com/x'],
            trustForwardedHeaders: true,
        );

        self::assertNull($resolver->full());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function requestTargets(): iterable
    {
        yield 'unencoded space is encoded' => ['/my file.pdf?q=a b', 'http://example.com/my%20file.pdf?q=a%20b'];
        yield 'encoded stays encoded' => ['/a%20b?x=%26', 'http://example.com/a%20b?x=%26'];
        yield 'absolute form keeps validated host' => ['http://evil.com/x?y=1', 'http://example.com/x?y=1'];
        yield 'fragment is dropped' => ['/a#frag', 'http://example.com/a'];
        yield 'empty query kept' => ['/a?', 'http://example.com/a?'];
        yield 'relative target' => ['a/b', 'http://example.com/a/b'];
        yield 'double slash path is not a host' => ['//evil.com/x', 'http://example.com//evil.com/x'];
        yield 'unicode is encoded' => ['/ঢাকা', 'http://example.com/%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE'];
    }

    #[DataProvider('requestTargets')]
    public function testRequestTarget(string $uri, string $expected): void
    {
        self::assertSame(
            $expected,
            (new NativeURLResolver(['HTTP_HOST' => 'example.com', 'REQUEST_URI' => $uri]))->full(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function basePaths(): iterable
    {
        yield 'front controller at root' => ['/index.php', '/users/1', 'https://example.com'];
        yield 'subdirectory' => ['/app/public/index.php', '/app/public/users', 'https://example.com/app/public'];
        yield 'front controller in url' => [
            '/app/index.php',
            '/app/index.php/users',
            'https://example.com/app/index.php',
        ];
        yield 'rewritten elsewhere' => ['/app/index.php', '/other/path', 'https://example.com'];
        yield 'prefix is not a directory match' => ['/app/index.php', '/application', 'https://example.com'];
        yield 'relative script name' => ['index.php', '/users', 'https://example.com'];
    }

    #[DataProvider('basePaths')]
    public function testRootIncludesBasePath(string $script, string $uri, string $expected): void
    {
        $resolver = new NativeURLResolver(
            ['HTTPS' => 'on', 'HTTP_HOST' => 'example.com', 'SCRIPT_NAME' => $script, 'REQUEST_URI' => $uri],
        );

        self::assertSame($expected, $resolver->root());
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function referers(): iterable
    {
        yield 'https' => ['https://example.com/a', 'https://example.com/a'];
        yield 'http' => ['http://example.com/', 'http://example.com/'];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'data' => ['data:text/html,x', null];
        yield 'relative' => ['/a', null];
        yield 'malformed' => ['https://exa mple.com', null];
        yield 'crlf' => ["https://example.com/\r\nX: 1", null];
        yield 'empty' => ['', null];
        yield 'non string' => [['x'], null];
    }

    #[DataProvider('referers')]
    public function testPreviousOnlyReturnsValidHttpReferers(mixed $referer, ?string $expected): void
    {
        self::assertSame($expected, (new NativeURLResolver(['HTTP_REFERER' => $referer]))->previous());
    }

    public function testNonStringServerValuesAreIgnored(): void
    {
        $resolver = new NativeURLResolver(
            ['HTTP_HOST' => ['example.com'], 'SERVER_NAME' => 123, 'REQUEST_URI' => null],
        );

        self::assertNull($resolver->full());
    }
}
