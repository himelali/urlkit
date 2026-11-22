<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SanitizationTest extends TestCase
{
    private SecurityManager $security;

    protected function setUp(): void
    {
        $this->security = new SecurityManager(dns: new FakeDNSResolver());
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function links(): iterable
    {
        yield 'plain https' => ['https://example.com/page', 'https://example.com/page'];
        yield 'surrounding whitespace' => ["  https://example.com/  \n", 'https://example.com/'];
        yield 'spaces encoded' => ['https://example.com/my file.pdf', 'https://example.com/my%20file.pdf'];
        yield 'quotes and angle brackets encoded' => [
            'https://example.com/?q="><script>',
            'https://example.com/?q=%22%3E%3Cscript%3E',
        ];
        yield 'credentials stripped' => ['https://paypal.com:x@evil.com/login', 'https://evil.com/login'];
        yield 'relative link' => ['/about', '/about'];
        yield 'mailto' => ['mailto:hello@example.com', 'mailto:hello@example.com'];
        yield 'tel' => ['tel:+15551234567', 'tel:+15551234567'];
        yield 'localhost link is fine for browsers' => ['http://localhost:3000/', 'http://localhost:3000/'];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'javascript with tab' => ["java\tscript:alert(1)", null];
        yield 'javascript with newline' => ["java\nscript:alert(1)", null];
        yield 'javascript with leading controls' => ["\x00\x01 JAVASCRIPT:alert(1)", null];
        yield 'data' => ['data:text/html,<script>alert(1)</script>', null];
        yield 'vbscript' => ['vbscript:msgbox(1)', null];
        yield 'backslash host trick' => ['https:\\\\evil.com', null];
        yield 'backslash path stays a path' => ['/\\evil.com', '/%5Cevil.com'];
        yield 'encoded crlf' => ['https://example.com/%0d%0a', null];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('links')]
    public function testSanitizeURL(string $input, ?string $expected): void
    {
        self::assertSame($expected, $this->security->sanitizeURL($input));
    }

    public function testFallback(): void
    {
        self::assertSame('#', $this->security->sanitizeURL('javascript:alert(1)', '#'));
        self::assertSame(
            'about:blank',
            $this->security->sanitizeURL('https://exa mple.com/', 'about:blank'),
            'An unparseable host is never repaired.',
        );
    }

    public function testCustomPolicy(): void
    {
        $strict = SecurityPolicy::forLinks()->withAllowedHosts(['example.com']);

        self::assertSame('https://example.com/x', $this->security->sanitizeURL('https://example.com/x', null, $strict));
        self::assertNull($this->security->sanitizeURL('https://other.com/x', null, $strict));
    }
}
