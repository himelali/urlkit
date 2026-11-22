<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Integrations\Symfony\SymfonyURLResolver;
use Himelali\URLKit\UrlKit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class SymfonyURLResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        UrlKit::useServices(null);
    }

    private static function resolver(?Request $request): SymfonyURLResolver
    {
        $stack = new RequestStack();
        if ($request !== null) {
            $stack->push($request);
        }

        return new SymfonyURLResolver($stack);
    }

    public function testResolvesTheCurrentRequest(): void
    {
        $request = Request::create(
            'https://example.com/products/42?b=2&a=1',
            server: ['HTTP_REFERER' => 'https://google.com/?q=x'],
        );
        $resolver = self::resolver($request);

        self::assertSame('https://example.com/products/42', $resolver->current());
        self::assertSame(
            'https://example.com/products/42?b=2&a=1',
            $resolver->full(),
            'The query order is kept, unlike Request::getUri().',
        );
        self::assertSame('https://google.com/?q=x', $resolver->previous());
        self::assertSame('https://example.com', $resolver->root());
    }

    public function testNonDefaultPortAndBaseUrl(): void
    {
        $request = Request::create('http://example.com:8080/app/index.php/users', server: [
            'SCRIPT_FILENAME' => '/var/www/app/index.php',
            'SCRIPT_NAME' => '/app/index.php',
            'PHP_SELF' => '/app/index.php/users',
        ]);
        $resolver = self::resolver($request);

        self::assertSame('http://example.com:8080/app/index.php/users', $resolver->full());
        self::assertSame('http://example.com:8080/app/index.php', $resolver->root());
    }

    public function testWithoutRequestEverythingIsNull(): void
    {
        $resolver = self::resolver(null);

        self::assertNull($resolver->current());
        self::assertNull($resolver->full());
        self::assertNull($resolver->previous());
        self::assertNull($resolver->root());
    }

    public function testUntrustedHostReturnsNull(): void
    {
        Request::setTrustedHosts(['^example\.com$']);
        $resolver = self::resolver(Request::create('https://evil.com/x'));

        // Symfony throws only on the first getHost() call and returns "" afterwards: every call must stay null.
        self::assertNull($resolver->full());
        self::assertNull($resolver->current());
        self::assertNull($resolver->root());
        self::assertNull($resolver->full());
    }

    public function testMalformedRequestUriReturnsNull(): void
    {
        $request = Request::create('https://example.com/');
        $request->server->set('REQUEST_URI', '/a b<script>');

        self::assertNull(self::resolver($request)->full());
    }

    public function testInvalidReferersAreIgnored(): void
    {
        foreach (['javascript:alert(1)', '/relative', 'https://exa mple.com', ''] as $referer) {
            $resolver = self::resolver(Request::create('https://example.com/', server: ['HTTP_REFERER' => $referer]));

            self::assertNull($resolver->previous(), $referer);
        }
    }

    public function testWorksWithTheStaticApi(): void
    {
        UrlKit::setResolver(self::resolver(Request::create('https://example.com/docs/intro?x=1')));

        self::assertSame('https://example.com/docs/intro', UrlKit::current());
        self::assertSame('https://example.com/pricing', UrlKit::to('/pricing'));
        self::assertTrue(UrlKit::isSafeRedirect('https://example.com/account'));
        self::assertFalse(UrlKit::isSafeRedirect('https://evil.com/'));
    }
}
