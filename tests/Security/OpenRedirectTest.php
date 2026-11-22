<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenRedirectTest extends TestCase
{
    private const BASE = 'https://example.com/app';

    private SecurityManager $security;

    protected function setUp(): void
    {
        $this->security = new SecurityManager(dns: new FakeDNSResolver());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeTargets(): iterable
    {
        yield 'absolute path' => ['/account/settings'];
        yield 'relative path' => ['settings?tab=2'];
        yield 'query only' => ['?page=2'];
        yield 'fragment only' => ['#top'];
        yield 'root' => ['/'];
        yield 'same host' => ['https://example.com/dashboard'];
        yield 'same host http' => ['http://example.com/'];
        yield 'same host other case' => ['https://EXAMPLE.com/x'];
        yield 'allowed subdomain' => ['https://accounts.example.com/login'];
        yield 'allowed partner' => ['https://partner.org/callback'];
        yield 'protocol relative to allowed host' => ['//partner.org/x'];
        yield 'encoded slashes stay in the path' => ['/%2F%2Fevil.com'];
    }

    #[DataProvider('safeTargets')]
    public function testSafeTargets(string $target): void
    {
        self::assertTrue(
            $this->security->isSafeRedirect($target, self::BASE, ['*.example.com', 'partner.org']),
            $target,
        );
        self::assertSame(
            $target,
            $this->security->safeRedirect($target, '/home', self::BASE, ['*.example.com', 'partner.org']),
        );
    }

    /**
     * Known open-redirect payloads.
     *
     * @return iterable<string, array{string}>
     */
    public static function unsafeTargets(): iterable
    {
        yield 'external host' => ['https://evil.com/'];
        yield 'protocol relative' => ['//evil.com'];
        yield 'protocol relative with path' => ['//evil.com/example.com'];
        yield 'triple slash' => ['///evil.com'];
        yield 'quadruple slash' => ['////evil.com'];
        yield 'backslash' => ['/\\evil.com'];
        yield 'double backslash' => ['\\\\evil.com'];
        yield 'backslash after scheme' => ['https:\\\\evil.com'];
        yield 'userinfo trick' => ['https://example.com@evil.com/'];
        yield 'credentials on own host' => ['https://user:pass@example.com/'];
        yield 'suffix lookalike' => ['https://example.com.evil.com/'];
        yield 'prefix lookalike' => ['https://evilexample.com/'];
        yield 'apex not covered by wildcard' => ['https://partner.org.evil.com/'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript after newline' => ["/\njavascript:alert(1)"];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'encoded crlf header injection' => ['/%0D%0ALocation:%20https://evil.com'];
        yield 'raw crlf' => ["/\r\nLocation: https://evil.com"];
        yield 'tab' => ["/\t/evil.com"];
        yield 'leading space' => [' //evil.com'];
        yield 'ftp to own host' => ['ftp://example.com/'];
        yield 'numeric host' => ['http://2130706433/'];
        yield 'empty host with scheme' => ['https:///evil.com'];
    }

    #[DataProvider('unsafeTargets')]
    public function testUnsafeTargets(string $target): void
    {
        self::assertFalse(
            $this->security->isSafeRedirect($target, self::BASE, ['*.example.com', 'partner.org']),
            $target,
        );
        self::assertSame(
            '/home',
            $this->security->safeRedirect($target, '/home', self::BASE, ['*.example.com', 'partner.org']),
        );
    }

    public function testWithoutBaseOrAllowlistOnlyHostlessReferencesAreSafe(): void
    {
        self::assertTrue($this->security->isSafeRedirect('/account'));
        self::assertFalse($this->security->isSafeRedirect('https://example.com/'));
        self::assertFalse($this->security->isSafeRedirect('//example.com/'));
    }

    public function testInvalidAllowlistPatternsFailLoudly(): void
    {
        $this->expectException(URLException::class);

        $this->security->isSafeRedirect('/x', self::BASE, ['not a host']);
    }
}
