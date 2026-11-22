<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Security;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Security\SecurityPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityPolicyTest extends TestCase
{
    public function testStrictDefaults(): void
    {
        $policy = new SecurityPolicy();

        self::assertSame(['http', 'https'], $policy->allowedSchemes);
        self::assertFalse($policy->allowRelative);
        self::assertFalse($policy->allowCredentials);
        self::assertFalse($policy->allowPrivateNetworks);
        self::assertTrue($policy->allowIPAddresses);
        self::assertFalse($policy->allowAmbiguousHosts);
        self::assertTrue($policy->allowUnicodeHosts);
        self::assertNull($policy->allowedPorts);
        self::assertNull($policy->allowedHosts);
        self::assertSame([], $policy->blockedHosts);
        self::assertSame(8192, $policy->maxLength);
        self::assertTrue($policy->rejectEncodedControlCharacters);
    }

    public function testPresets(): void
    {
        self::assertSame([80, 443], SecurityPolicy::forOutboundRequests()->allowedPorts);
        self::assertFalse(SecurityPolicy::forOutboundRequests()->allowPrivateNetworks);

        $links = SecurityPolicy::forLinks();
        self::assertSame(['http', 'https', 'mailto', 'tel'], $links->allowedSchemes);
        self::assertTrue($links->allowRelative);
        self::assertTrue($links->allowPrivateNetworks);
        self::assertFalse($links->allowCredentials);

        $redirects = SecurityPolicy::forRedirects(['Example.com']);
        self::assertTrue($redirects->allowRelative);
        self::assertSame(['example.com'], $redirects->allowedHosts);
        self::assertSame([], SecurityPolicy::forRedirects()->allowedHosts, 'An empty list allows no host.');
    }

    public function testWithersAreImmutable(): void
    {
        $base = new SecurityPolicy();

        self::assertSame(['https'], $base->withAllowedSchemes(['HTTPS'])->allowedSchemes);
        self::assertSame(['example.com'], $base->withAllowedHosts(['example.com'])->allowedHosts);
        self::assertNull($base->withAllowedHosts(['a.com'])->withAllowedHosts(null)->allowedHosts);
        self::assertSame(['10.0.0.0/8'], $base->withBlockedHosts(['10.0.0.0/8'])->blockedHosts);
        self::assertSame([443], $base->withAllowedPorts([443, 443])->allowedPorts);
        self::assertNull($base->withAllowedPorts([443])->withAllowedPorts(null)->allowedPorts);
        self::assertTrue($base->withRelative()->allowRelative);
        self::assertTrue($base->withCredentials()->allowCredentials);
        self::assertTrue($base->withPrivateNetworks()->allowPrivateNetworks);
        self::assertFalse($base->withIPAddresses(false)->allowIPAddresses);
        self::assertTrue($base->withAmbiguousHosts()->allowAmbiguousHosts);
        self::assertFalse($base->withUnicodeHosts(false)->allowUnicodeHosts);
        self::assertSame(100, $base->withMaxLength(100)->maxLength);
        self::assertFalse($base->withEncodedControlCharacters()->rejectEncodedControlCharacters);

        $chained = $base->withAllowedPorts([443])->withRelative();
        self::assertSame([443], $chained->allowedPorts, 'Other settings are kept.');
        self::assertTrue($chained->allowRelative);
        self::assertNull($base->allowedPorts, 'The original is unchanged.');
        self::assertFalse($base->allowRelative);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function patterns(): iterable
    {
        yield 'hostname' => ['Example.COM.', 'example.com'];
        yield 'wildcard' => ['*.Example.com', '*.example.com'];
        yield 'ipv4' => ['192.0.2.1', '192.0.2.1'];
        yield 'ipv6 bracketed' => ['[2001:DB8::0:1]', '2001:db8::1'];
        yield 'ipv6 bare' => ['::1', '::1'];
        yield 'cidr v4' => ['10.0.0.0/8', '10.0.0.0/8'];
        yield 'cidr v6' => ['FC00::/7', 'fc00::/7'];
    }

    #[DataProvider('patterns')]
    public function testHostPatternsAreNormalized(string $pattern, string $expected): void
    {
        self::assertSame([$expected], SecurityPolicy::normalizeHostPatterns([$pattern]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPatterns(): iterable
    {
        yield 'space' => ['not a host'];
        yield 'url' => ['https://example.com'];
        yield 'bare wildcard' => ['*'];
        yield 'mid wildcard' => ['a.*.com'];
        yield 'wildcard ip' => ['*.10.0.0.1'];
        yield 'numeric alias' => ['2130706433'];
        yield 'cidr too wide' => ['10.0.0.0/33'];
        yield 'cidr v6 too wide' => ['::/129'];
        yield 'cidr not ip' => ['example.com/8'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidPatterns')]
    public function testInvalidPatternsThrow(string $pattern): void
    {
        $this->expectException(URLException::class);

        new SecurityPolicy(allowedHosts: [$pattern]);
    }

    public function testInvalidSchemeThrows(): void
    {
        $this->expectException(URLException::class);

        new SecurityPolicy(allowedSchemes: ['ht tp']);
    }

    public function testInvalidPortThrows(): void
    {
        $this->expectException(URLException::class);

        new SecurityPolicy(allowedPorts: [70000]);
    }

    public function testInvalidMaxLengthThrows(): void
    {
        $this->expectException(URLException::class);

        new SecurityPolicy(maxLength: 0);
    }
}
