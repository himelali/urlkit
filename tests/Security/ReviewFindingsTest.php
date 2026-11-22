<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\AssetManager;
use Himelali\URLKit\Managers\ProtocolManager;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Managers\SignatureManager;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the independent security review (Phase 11). Each case is the reviewer's repro.
 */
final class ReviewFindingsTest extends TestCase
{
    /**
     * Finding 1 (high): hosts written with Unicode digits or dots that browsers and libcurl map
     * (UTS #46) to internal addresses.
     *
     * @return iterable<string, array{string}>
     */
    public static function unicodeIpHosts(): iterable
    {
        yield 'fullwidth loopback' => ['http://１２７.０.０.１/'];
        yield 'fullwidth metadata' => ['http://１６９.２５４.１６９.２５４/latest/'];
        yield 'ideographic full stop' => ['http://169。254。169。254/'];
        yield 'circled digit' => ['http://10.0.0.①/'];
        yield 'mathematical bold digits' => ['http://𝟏𝟐𝟕.0.0.𝟏/'];
        yield 'fullwidth hex' => ['http://０ｘ７ｆ.１/'];
    }

    #[DataProvider('unicodeIpHosts')]
    #[RequiresPhpExtension('intl')]
    public function testUnicodeNotationsOfInternalAddressesAreRejected(string $url): void
    {
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), new FakeDNSResolver());

        $result = $security->check($url);

        self::assertFalse($result->isSafe(), $url);
        self::assertTrue($result->has(Violation::PrivateNetwork), $url . ': ' . implode('; ', $result->reasons()));
        self::assertTrue($security->isPrivateHost($url));
    }

    #[RequiresPhpExtension('intl')]
    public function testUnicodeNotationsCannotBypassOtherRules(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());
        $policy = (new SecurityPolicy())->withIPAddresses(false)->withBlockedHosts(['8.8.8.0/24']);

        $result = $security->check('https://８.８.８.８/', $policy);

        self::assertTrue($result->has(Violation::IPAddressNotAllowed));
        self::assertTrue($result->has(Violation::HostBlocked));
        self::assertTrue($result->has(Violation::AmbiguousHost), 'A non-ASCII IP notation is obfuscation.');
        self::assertTrue($security->isPrivateHost('１０.0.0.1'));
        self::assertFalse($security->isPublicHost('１０.0.0.1'));
        self::assertTrue($security->isBlockedHost('１０.0.0.1', ['10.0.0.0/8']));
        self::assertSame('127.0.0.1', IPAddress::normalize('１２７.０.０.１'));
    }

    /**
     * Finding 2 (high): the URL given to the transport must use exactly the pinned name.
     */
    public function testConnectionUrlUsesThePinnedName(): void
    {
        $dns = new FakeDNSResolver(
            ['rebind.attacker.com' => ['93.184.215.14'], 'xn--fa-hia.attacker.com' => ['93.184.215.14']],
        );
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        $trailingDot = $security->connectionTarget($security->checkResolved('http://rebind.attacker.com./x'));
        self::assertNotNull($trailingDot);
        self::assertSame('http://rebind.attacker.com/x', $trailingDot->url);
        self::assertSame(['rebind.attacker.com:80:93.184.215.14'], $trailingDot->curlResolveEntries());

        if (function_exists('idn_to_ascii')) {
            $idn = $security->connectionTarget($security->checkResolved('http://faß.attacker.com/'));
            self::assertNotNull($idn);
            self::assertSame(
                'http://xn--fa-hia.attacker.com/',
                $idn->url,
                'No transitional re-mapping by the client is possible.',
            );
        }

        $ip = $security->connectionTarget($security->checkResolved('http://[2606:4700:4700::1111]/'));
        self::assertNotNull($ip);
        self::assertSame([], $ip->curlResolveEntries(), 'IP literals are not resolved, so nothing is pinned.');
    }

    #[RequiresPhpExtension('intl')]
    public function testAllowedAmbiguousHostsAreSentInCanonicalForm(): void
    {
        $security = new SecurityManager((new SecurityPolicy())->withAmbiguousHosts(), new FakeDNSResolver());

        self::assertSame(
            'https://8.8.8.8/',
            $security->connectionTarget($security->checkResolved('https://０ｘ０８０８０８０８/'))?->url,
        );
    }

    /**
     * Without ext-intl a Unicode host cannot be mapped, so it must fail closed. Simulated by
     * asserting the documented rule through the check itself where intl is missing.
     */
    public function testUnicodeHostsFailClosedWithoutUts46(): void
    {
        if (function_exists('idn_to_ascii')) {
            self::assertTrue(true, 'Covered by NoExtensionsTest when intl and polyfills are absent.');

            return;
        }

        self::assertSame(
            [Violation::InvalidHost],
            (new SecurityManager(dns: new FakeDNSResolver()))->check('http://１２７.０.０.１/')->violations(),
        );
    }

    /**
     * Hardening: non-global IPv6, more special-use names, encoded C1/line separators.
     *
     * @return iterable<string, array{string}>
     */
    public static function nonPublicHosts(): iterable
    {
        yield 'SIIT loopback' => ['http://[::ffff:0:127.0.0.1]/'];
        yield 'outside 2000::/3' => ['http://[::1:0:0:1]/'];
        yield 'reserved 1::' => ['http://[1::]/'];
        yield 'localdomain' => ['http://db.localdomain/'];
        yield 'onion' => ['http://example.onion/'];
        yield 'alt' => ['http://name.alt/'];
        yield 'reverse dns' => ['http://1.0.0.127.in-addr.arpa/'];
    }

    #[DataProvider('nonPublicHosts')]
    public function testMoreNonPublicHosts(string $url): void
    {
        self::assertTrue(
            (new SecurityManager(dns: new FakeDNSResolver()))->check($url)->has(Violation::PrivateNetwork),
            $url,
        );
    }

    public function testEncodedC1ControlsAndLineSeparatorsAreRejected(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());

        $urls = [
            'https://example.com/%C2%85',
            'https://example.com/%e2%80%a8',
            'https://example.com/?a=%E2%80%A9',
        ];
        foreach ($urls as $url) {
            self::assertSame([Violation::EncodedControlCharacters], $security->check($url)->violations(), $url);
        }
    }

    public function testSanitizeRefusesBackslashesInTheAuthority(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());

        self::assertNull($security->sanitizeURL('https://trusted.com\@evil.com/'));
        self::assertNull($security->sanitizeURL('//trusted.com\@evil.com/'));
        self::assertSame('/a%5Cb', $security->sanitizeURL('/a\b'), 'A backslash in the path stays on the same host.');
    }

    public function testSanitizeRefusesEntitiesBeforeTheScheme(): void
    {
        $security = new SecurityManager(dns: new FakeDNSResolver());

        self::assertNull($security->sanitizeURL('jav&#x09;ascript:alert(1)'));
        self::assertNull($security->sanitizeURL('javascript&colon;alert(1):x'));
        self::assertSame('https://example.com/?a=1&b=2', $security->sanitizeURL('https://example.com/?a=1&b=2'));
    }

    public function testSignedUrlsRejectDotSegments(): void
    {
        $signatures = new SignatureManager(str_repeat('k', 32));
        $signed = $signatures->sign('https://example.com/files/a/b')->toString();

        self::assertTrue($signatures->verify($signed));
        self::assertFalse($signatures->verify(str_replace('/files/a/b', '/files/x/../a/b', $signed)));
        self::assertFalse($signatures->verify(str_replace('/files/a/b', '/files/x/%2e%2e/a/b', $signed)));
        self::assertStringStartsWith(
            'https://example.com/files/b?signature=',
            $signatures->sign('https://example.com/files/a/../b')->toString(),
            'Signing removes dot segments.',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousDeepLinkSchemes(): iterable
    {
        foreach (['ms-msdt', 'search-ms', 'ms-officecmd', 'jar', 'mhtml', 'jscript', 'wscript'] as $scheme) {
            yield $scheme => [$scheme];
        }
    }

    #[DataProvider('dangerousDeepLinkSchemes')]
    public function testMoreDangerousDeepLinkSchemes(string $scheme): void
    {
        $this->expectException(InvalidSchemeException::class);

        (new ProtocolManager())->deepLink($scheme, 'x');
    }

    public function testMailtoRefusesQuotedLocalParts(): void
    {
        $this->expectException(URLException::class);

        (new ProtocolManager())->mailto('"x,attacker@evil.com"@example.com');
    }

    public function testWebsocketRefusesUserinfoInHostForm(): void
    {
        $this->expectException(URLException::class);

        (new ProtocolManager())->websocket('good.com@evil.com');
    }

    public function testVersionedRejectsNulBytesWithALibraryException(): void
    {
        $this->expectException(URLException::class);

        (new AssetManager(publicPath: sys_get_temp_dir()))->versioned('..%00/x', null, 'https://example.com');
    }
}
