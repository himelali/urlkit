<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\Parser;
use Himelali\URLKit\ValueObjects\Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parsing-level security guarantees. Policy checks (allowed schemes, private IPs, ...) belong to the
 * security layer; these tests pin down that the parser itself extracts the *real* host and never
 * lets injection characters through.
 */
final class ParsingSecurityTest extends TestCase
{
    /**
     * Classic host-confusion payloads used in open-redirect and SSRF bypasses.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function hostConfusion(): iterable
    {
        yield 'userinfo looks like trusted host' => ['https://trusted.com@evil.com/', 'evil.com'];
        yield 'userinfo with password' => ['https://trusted.com:443@evil.com/', 'evil.com'];
        yield 'fragment hides at sign' => ['https://evil.com#@trusted.com/', 'evil.com'];
        yield 'query hides at sign' => ['https://evil.com?@trusted.com/', 'evil.com'];
        yield 'path hides at sign' => ['https://evil.com/@trusted.com', 'evil.com'];
        yield 'subdomain of attacker' => ['https://trusted.com.evil.com/', 'trusted.com.evil.com'];
        yield 'encoded at sign is not a delimiter' => ['https://trusted.com%40evil.com/', 'trusted.com%40evil.com'];
    }

    #[DataProvider('hostConfusion')]
    public function testExtractsTheRealHost(string $url, string $host): void
    {
        self::assertSame($host, (new Parser())->parse($url)->host());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function injectionPayloads(): iterable
    {
        yield 'CRLF header injection' => ["https://example.com/%0d%0a\r\nLocation: https://evil.com"];
        yield 'LF only' => ["https://example.com/\nX: y"];
        yield 'CR only' => ["https://example.com/\rX: y"];
        yield 'null byte truncation' => ["https://example.com\0.evil.com/"];
        yield 'tab in scheme' => ["java\tscript:alert(1)"];
        yield 'newline in scheme' => ["java\nscript:alert(1)"];
        yield 'backslash authority confusion' => ['https://trusted.com\\@evil.com/'];
        yield 'leading whitespace' => ['  javascript:alert(1)'];
        yield 'delete character' => ["https://example.com/\x7F"];
    }

    #[DataProvider('injectionPayloads')]
    public function testRejectsInjectionPayloads(string $url): void
    {
        $this->expectException(InvalidURLException::class);

        (new Parser())->parse($url);
    }

    public function testEncodedCrlfStaysEncoded(): void
    {
        $url = (new Parser())->parse('https://example.com/a%0D%0Ab');

        self::assertSame('/a%0D%0Ab', $url->path());
        self::assertSame('https://example.com/a%0D%0Ab', $url->toString());
    }

    /**
     * Syntax validation is not security validation: these are well-formed URIs.
     * Rejecting them is the job of the security policy, not the parser.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function dangerousButSyntacticallyValid(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)', 'javascript'];
        yield 'mixed case javascript' => ['JaVaScRiPt:alert(1)', 'JaVaScRiPt'];
        yield 'data' => ['data:text/html;base64,PHNjcmlwdD4=', 'data'];
        yield 'vbscript' => ['vbscript:msgbox(1)', 'vbscript'];
        yield 'file' => ['file:///etc/passwd', 'file'];
    }

    #[DataProvider('dangerousButSyntacticallyValid')]
    public function testDangerousSchemesAreParsedNotApproved(string $url, string $scheme): void
    {
        self::assertSame($scheme, (new Parser())->parse($url)->scheme());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function numericLoopbackAliases(): iterable
    {
        yield 'decimal' => ['http://2130706433/'];
        yield 'hex' => ['http://0x7f000001/'];
        yield 'short' => ['http://127.1/'];
        yield 'octal' => ['http://0177.0.0.1/'];
    }

    /**
     * These are valid reg-names per RFC 3986 but resolve to 127.0.0.1 in browsers and curl.
     * They must be recognizable so the security layer can treat them as IP addresses.
     */
    #[DataProvider('numericLoopbackAliases')]
    public function testNumericHostAliasesAreDetectable(string $url): void
    {
        $host = (new Parser())->parse($url)->host();
        self::assertNotNull($host);

        $domain = Domain::fromString($host);
        self::assertFalse($domain->isIPv4());
        self::assertTrue($domain->isNumeric());
    }
}
