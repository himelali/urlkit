<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityManagerTest extends TestCase
{
    private SecurityManager $security;

    protected function setUp(): void
    {
        $this->security = new SecurityManager(dns: new FakeDNSResolver());
    }

    public function testCheckReportsEveryViolation(): void
    {
        $result = $this->security->check('ftp://user:pw@127.0.0.1:21/%0d%0a');

        self::assertFalse($result->isSafe());
        self::assertSame(
            [
                Violation::SchemeNotAllowed,
                Violation::Credentials,
                Violation::PrivateNetwork,
                Violation::EncodedControlCharacters,
            ],
            $result->violations(),
        );
        self::assertSame(Violation::SchemeNotAllowed, $result->firstViolation());
        self::assertTrue($result->has(Violation::Credentials));
        self::assertFalse($result->has(Violation::HostBlocked));
        self::assertSame('ftp://user:pw@127.0.0.1:21/%0d%0a', $result->url());
        self::assertInstanceOf(URLComponents::class, $result->components());
        self::assertSame([], $result->resolvedAddresses());
        self::assertSame(
            [
                'safe' => false,
                'violations' => ['scheme_not_allowed', 'credentials', 'private_network', 'encoded_control_characters'],
                'reasons' => $result->reasons(),
                'resolved_addresses' => [],
            ],
            $result->toArray(),
        );
        self::assertCount(4, $result->reasons());
    }

    public function testSafeResult(): void
    {
        $result = $this->security->check('https://example.com/');

        self::assertTrue($result->isSafe());
        self::assertSame([], $result->violations());
        self::assertNull($result->firstViolation());
        self::assertSame([], $result->reasons());
    }

    public function testEveryViolationHasAMessage(): void
    {
        foreach (Violation::cases() as $violation) {
            self::assertNotSame('', $violation->message());
        }
    }

    public function testRelativeUrls(): void
    {
        self::assertSame([Violation::RelativeNotAllowed], $this->security->check('/path')->violations());
        self::assertTrue($this->security->isSafeURL('/path', (new SecurityPolicy())->withRelative()));
        self::assertTrue(
            $this->security->check(
                '//evil.com',
                (new SecurityPolicy())->withRelative()->withAllowedHosts(['good.com']),
            )->has(Violation::HostNotAllowed),
        );
        self::assertTrue(
            $this->security->check('///evil.com', (new SecurityPolicy())->withRelative())->has(Violation::MissingHost),
        );
    }

    public function testCustomSchemeWithoutHost(): void
    {
        $policy = (new SecurityPolicy())->withAllowedSchemes(['mailto']);

        self::assertTrue($this->security->isSafeURL('mailto:a@example.com', $policy));
        self::assertFalse($this->security->isSafeURL('https://example.com', $policy));
    }

    public function testComponentsWithoutHostForWebSchemeAreRejected(): void
    {
        $result = $this->security->check(new URLComponents(scheme: 'https', path: '/x'));

        self::assertSame([Violation::MissingHost], $result->violations());
    }

    public function testSafeURLAndAssertSafe(): void
    {
        self::assertSame('https://example.com/', $this->security->safeURL('https://example.com/'));
        self::assertSame('/fallback', $this->security->safeURL('javascript:alert(1)', '/fallback'));
        self::assertNull($this->security->safeURL('not a url'));
        self::assertSame('https://example.com/', $this->security->assertSafe('https://example.com/')->toString());
    }

    public function testAssertSafeThrowsWithViolations(): void
    {
        try {
            $this->security->assertSafe('javascript:alert(1)');
            self::fail('Expected exception.');
        } catch (UnsafeURLException $e) {
            self::assertSame([Violation::SchemeNotAllowed], $e->violations());
            self::assertStringContainsString('the scheme is not allowed', $e->getMessage());
        }
    }

    public function testAssertSafeOnUnparseableInput(): void
    {
        try {
            $this->security->assertSafe("bad\r\nurl");
            self::fail('Expected exception.');
        } catch (UnsafeURLException $e) {
            self::assertSame([Violation::InvalidURL], $e->violations());
            self::assertStringNotContainsString("\r", $e->getMessage());
        }
    }

    public function testIsAllowedScheme(): void
    {
        self::assertTrue($this->security->isAllowedScheme('HTTPS://example.com'));
        self::assertFalse($this->security->isAllowedScheme('ftp://example.com'));
        self::assertTrue($this->security->isAllowedScheme('ftp://example.com', ['FTP']));
        self::assertFalse($this->security->isAllowedScheme('/relative'));
        self::assertFalse($this->security->isAllowedScheme('not a url'));
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function hostPatterns(): iterable
    {
        yield 'exact' => ['https://example.com/x', ['example.com'], true];
        yield 'exact case and dot' => ['https://EXAMPLE.com./x', ['example.com'], true];
        yield 'bare host input' => ['example.com', ['example.com'], true];
        yield 'subdomain not exact' => ['https://a.example.com/', ['example.com'], false];
        yield 'wildcard subdomain' => ['https://a.b.example.com/', ['*.example.com'], true];
        yield 'wildcard excludes apex' => ['https://example.com/', ['*.example.com'], false];
        yield 'wildcard lookalike' => ['https://evilexample.com/', ['*.example.com'], false];
        yield 'ip exact' => ['http://192.0.2.1/', ['192.0.2.1'], true];
        yield 'ipv6 notation' => ['http://[2001:db8:0::1]/', ['2001:DB8::1'], true];
        yield 'cidr' => ['http://10.20.30.40/', ['10.0.0.0/8'], true];
        yield 'cidr miss' => ['http://11.0.0.1/', ['10.0.0.0/8'], false];
        yield 'cidr numeric alias' => ['http://167772161/', ['10.0.0.0/8'], true];
        yield 'cidr mapped ipv6' => ['http://[::ffff:10.0.0.1]/', ['10.0.0.0/8'], true];
        yield 'ip pattern does not match name' => ['https://example.com/', ['10.0.0.0/8'], false];
        yield 'empty list' => ['https://example.com/', [], false];
        yield 'no host' => ['/relative', ['example.com'], false];
    }

    /**
     * @param list<string> $patterns
     */
    #[DataProvider('hostPatterns')]
    public function testHostPatternMatching(string $url, array $patterns, bool $expected): void
    {
        self::assertSame($expected, $this->security->isAllowedHost($url, $patterns));
        self::assertSame($expected, $this->security->isBlockedHost($url, $patterns));
    }

    public function testPolicyAllowAndBlockLists(): void
    {
        $policy = (new SecurityPolicy())
            ->withAllowedHosts(['*.example.com', 'example.com'])
            ->withBlockedHosts(['admin.example.com']);

        self::assertTrue($this->security->isSafeURL('https://example.com/', $policy));
        self::assertTrue($this->security->isSafeURL('https://api.example.com/', $policy));
        self::assertSame(
            [Violation::HostBlocked],
            $this->security->check('https://admin.example.com/', $policy)->violations(),
        );
        self::assertSame(
            [Violation::HostNotAllowed],
            $this->security->check('https://example.org/', $policy)->violations(),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function privateHosts(): iterable
    {
        yield 'loopback url' => ['http://127.0.0.1/', true];
        yield 'private bare ip' => ['192.168.0.1', true];
        yield 'numeric alias' => ['http://2130706433/', true];
        yield 'localhost' => ['localhost', true];
        yield 'single label' => ['http://intranet/', true];
        yield 'special-use tld' => ['printer.local', true];
        yield 'home.arpa' => ['nas.home.arpa', true];
        yield 'public name' => ['https://example.com/', false];
        yield 'public ip' => ['8.8.8.8', false];
        yield 'local-looking public name' => ['local.example.com', false];
    }

    #[DataProvider('privateHosts')]
    public function testPrivateAndPublicHosts(string $input, bool $private): void
    {
        self::assertSame($private, $this->security->isPrivateHost($input));
        self::assertSame(!$private, $this->security->isPublicHost($input));
    }

    public function testInvalidHostIsNeitherPrivateNorPublic(): void
    {
        self::assertFalse($this->security->isPrivateHost('not a host'));
        self::assertFalse($this->security->isPublicHost('not a host'));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function ipAddresses(): iterable
    {
        // [input, valid public, valid with private allowed]
        yield 'public v4' => ['8.8.8.8', true, true];
        yield 'private v4' => ['10.0.0.1', false, true];
        yield 'public v6' => ['2606:4700:4700::1111', true, true];
        yield 'bracketed v6' => ['[::1]', false, true];
        yield 'bracketed v4 is invalid' => ['[8.8.8.8]', false, false];
        yield 'decimal notation rejected' => ['134744072', false, false];
        yield 'hex notation rejected' => ['0x08080808', false, false];
        yield 'hostname' => ['example.com', false, false];
        yield 'empty' => ['', false, false];
    }

    #[DataProvider('ipAddresses')]
    public function testValidateIPAddress(string $ip, bool $public, bool $any): void
    {
        self::assertSame($public, $this->security->validateIPAddress($ip));
        self::assertSame($any, $this->security->validateIPAddress($ip, allowPrivate: true));
    }

    public function testDefaultPolicyIsExposedAndUsed(): void
    {
        $policy = (new SecurityPolicy())->withAllowedSchemes(['https']);
        $security = new SecurityManager($policy, new FakeDNSResolver());

        self::assertSame($policy, $security->policy());
        self::assertFalse($security->isSafeURL('http://example.com/'));
        self::assertTrue($security->isSafeURL('http://example.com/', new SecurityPolicy()), 'An explicit policy wins.');
    }

    public function testCurlResolveEntriesRequireASafeResolvedResult(): void
    {
        self::assertSame(
            [],
            $this->security->curlResolveEntries($this->security->check('https://example.com/')),
            'No addresses without checkResolved().',
        );
        self::assertSame(
            [],
            $this->security->curlResolveEntries(new SecurityResult('x', null, [Violation::InvalidURL])),
        );
    }
}
