<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Managers\Validator;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dangerous schemes, credentials, CRLF injection and malformed hosts under the default policy.
 */
final class DangerousInputTest extends TestCase
{
    private SecurityManager $security;
    private FakeDNSResolver $dns;

    protected function setUp(): void
    {
        $this->dns = new FakeDNSResolver();
        $this->security = new SecurityManager(dns: $this->dns);
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->dns->lookups, 'Policy checks must never perform DNS lookups.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousSchemes(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript mixed case' => ['JaVaScRiPt:alert(document.cookie)'];
        yield 'javascript with comment' => ['javascript://example.com/%0Aalert(1)'];
        yield 'data html' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='];
        yield 'data svg' => ['data:image/svg+xml,<svg/onload=alert(1)>'];
        yield 'vbscript' => ['vbscript:msgbox("x")'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'file windows' => ['file://C:/Windows/win.ini'];
        yield 'ftp' => ['ftp://example.com/x'];
        yield 'gopher' => ['gopher://127.0.0.1:6379/_FLUSHALL'];
        yield 'dict' => ['dict://127.0.0.1:11211/stats'];
        yield 'php wrapper' => ['php://filter/resource=/etc/passwd'];
        yield 'phar' => ['phar:///tmp/x.phar'];
        yield 'expect' => ['expect://id'];
        yield 'blob' => ['blob:https://example.com/uuid'];
    }

    #[DataProvider('dangerousSchemes')]
    public function testDangerousSchemesAreRejected(string $url): void
    {
        self::assertFalse($this->security->isSafeURL($url), $url);
        self::assertNull($this->security->safeURL($url));
        self::assertFalse($this->security->isAllowedScheme($url));
    }

    /**
     * Whitespace and control-character variants never get through: the strict parser rejects them.
     *
     * @return iterable<string, array{string}>
     */
    public static function obfuscatedSchemes(): iterable
    {
        yield 'leading space' => [' javascript:alert(1)'];
        yield 'tab inside' => ["java\tscript:alert(1)"];
        yield 'newline inside' => ["java\nscript:alert(1)"];
        yield 'null byte' => ["java\0script:alert(1)"];
        yield 'leading control' => ["\x01javascript:alert(1)"];
    }

    #[DataProvider('obfuscatedSchemes')]
    public function testObfuscatedSchemesAreRejectedAsInvalid(string $url): void
    {
        self::assertSame([Violation::InvalidURL], $this->security->check($url)->violations());
    }

    public function testSyntaxValidityIsNotSafety(): void
    {
        self::assertTrue((new Validator())->isValid('javascript:alert(1)'), 'Well-formed URI...');
        self::assertFalse($this->security->isSafeURL('javascript:alert(1)'), '...but not safe.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function credentialUrls(): iterable
    {
        yield 'user and password' => ['https://admin:secret@example.com/'];
        yield 'user only' => ['https://admin@example.com/'];
        yield 'phishing lookalike' => ['https://paypal.com@evil.com/login'];
        yield 'empty user' => ['https://:password@example.com/'];
    }

    #[DataProvider('credentialUrls')]
    public function testCredentialsAreRejectedByDefault(string $url): void
    {
        self::assertTrue($this->security->check($url)->has(Violation::Credentials));
        self::assertTrue($this->security->isSafeURL($url, (new SecurityPolicy())->withCredentials()));
    }

    public function testPasswordsNeverAppearInExceptions(): void
    {
        try {
            $this->security->assertSafe('https://admin:hunter2@127.0.0.1/');
            self::fail('Expected UnsafeURLException.');
        } catch (UnsafeURLException $e) {
            self::assertStringNotContainsString('hunter2', $e->getMessage());
            self::assertStringNotContainsString(
                'admin',
                $e->getMessage(),
                'Usernames are often tokens: the whole userinfo is masked.',
            );
            self::assertStringContainsString('https://***@127.0.0.1/', $e->getMessage());
            self::assertSame([Violation::Credentials, Violation::PrivateNetwork], $e->violations());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encodedInjection(): iterable
    {
        yield 'encoded crlf in path' => ['https://example.com/%0D%0ASet-Cookie:%20x=1'];
        yield 'encoded lf in query' => ['https://example.com/?next=%0aLocation:%20https://evil.com'];
        yield 'encoded null' => ['https://example.com/file.php%00.jpg'];
        yield 'encoded delete' => ['https://example.com/%7F'];
        yield 'encoded tab' => ['https://example.com/%09'];
    }

    #[DataProvider('encodedInjection')]
    public function testEncodedControlCharactersAreRejected(string $url): void
    {
        self::assertSame([Violation::EncodedControlCharacters], $this->security->check($url)->violations());
        self::assertTrue($this->security->isSafeURL($url, (new SecurityPolicy())->withEncodedControlCharacters()));
    }

    public function testRawCrlfIsRejectedByTheParser(): void
    {
        self::assertSame(
            [Violation::InvalidURL],
            $this->security->check("https://example.com/\r\nSet-Cookie: x=1")->violations(),
        );
    }

    /**
     * @return iterable<string, array{string, Violation}>
     */
    public static function malformedHosts(): iterable
    {
        yield 'sub-delims in host' => ['https://exa!mple.com/', Violation::InvalidHost];
        yield 'percent-encoded host' => ['https://ex%61mple.com/', Violation::InvalidHost];
        yield 'empty label' => ['https://example..com/', Violation::InvalidHost];
        yield 'leading hyphen' => ['https://-example.com/', Violation::InvalidHost];
        yield 'decimal ip' => ['https://2130706433/', Violation::AmbiguousHost];
        yield 'hex ip' => ['https://0x7f000001/', Violation::AmbiguousHost];
        yield 'octal ip' => ['https://0177.0.0.1/', Violation::AmbiguousHost];
        yield 'short ip' => ['https://127.1/', Violation::AmbiguousHost];
        yield 'hex public ip' => ['https://0x08080808/', Violation::AmbiguousHost];
    }

    #[DataProvider('malformedHosts')]
    public function testMalformedAndAmbiguousHostsAreRejected(string $url, Violation $violation): void
    {
        self::assertTrue(
            $this->security->check($url)->has($violation),
            implode(', ', $this->security->check($url)->reasons()),
        );
    }

    public function testAmbiguousPublicHostCanBeAllowedExplicitly(): void
    {
        self::assertTrue(
            $this->security->isSafeURL('https://0x08080808/', (new SecurityPolicy())->withAmbiguousHosts()),
        );
    }

    public function testOverlongUrlsAreRejectedBeforeParsing(): void
    {
        $url = 'https://example.com/' . str_repeat('a', 9000);

        self::assertSame([Violation::TooLong], $this->security->check($url)->violations());
        self::assertTrue($this->security->isSafeURL($url, (new SecurityPolicy())->withMaxLength(10000)));
    }

    public function testUnicodeHostsCanBeRejected(): void
    {
        $policy = (new SecurityPolicy())->withUnicodeHosts(false);

        self::assertTrue($this->security->check('https://xn--pple-43d.com/', $policy)->has(Violation::UnicodeHost));
        self::assertTrue($this->security->check('https://аpple.com/', $policy)->has(Violation::UnicodeHost));
        self::assertTrue($this->security->isSafeURL('https://apple.com/', $policy));
    }
}
