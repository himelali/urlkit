<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Server-side request forgery: private networks (any notation), IPv6, DNS resolution,
 * DNS rebinding and connection pinning.
 */
final class SSRFTest extends TestCase
{
    /**
     * Hosts that must never be fetched under the default policy, in every notation attackers use.
     *
     * @return iterable<string, array{string}>
     */
    public static function internalTargets(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/'];
        yield 'loopback range' => ['http://127.53.1.1/'];
        yield 'localhost' => ['http://localhost/'];
        yield 'localhost uppercase trailing dot' => ['http://LOCALHOST./'];
        yield 'localhost subdomain' => ['http://admin.localhost/'];
        yield 'unspecified' => ['http://0.0.0.0/'];
        yield 'rfc1918 10' => ['http://10.0.0.1/'];
        yield 'rfc1918 172' => ['http://172.16.0.1/'];
        yield 'rfc1918 192' => ['http://192.168.1.1/'];
        yield 'cgnat' => ['http://100.64.0.1/'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'link local' => ['http://169.254.0.1/'];
        yield 'broadcast' => ['http://255.255.255.255/'];
        yield 'multicast' => ['http://224.0.0.1/'];
        yield 'documentation' => ['http://192.0.2.1/'];
        yield 'ipv6 loopback' => ['http://[::1]/'];
        yield 'ipv6 unspecified' => ['http://[::]/'];
        yield 'ipv6 expanded loopback' => ['http://[0:0:0:0:0:0:0:1]/'];
        yield 'ipv6 unique local' => ['http://[fd00::1]/'];
        yield 'ipv6 link local' => ['http://[fe80::1]/'];
        yield 'ipv4-mapped loopback' => ['http://[::ffff:127.0.0.1]/'];
        yield 'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]/'];
        yield 'ipv4-mapped hex form' => ['http://[::ffff:7f00:1]/'];
        yield 'nat64 private' => ['http://[64:ff9b::10.0.0.1]/'];
        yield '6to4 loopback' => ['http://[2002:7f00:1::]/'];
        yield 'decimal loopback' => ['http://2130706433/'];
        yield 'hex loopback' => ['http://0x7f.0.0.1/'];
        yield 'octal loopback' => ['http://0177.0.0.1/'];
        yield 'short loopback' => ['http://127.1/'];
        yield 'single label intranet name' => ['http://intranet/'];
        yield 'mdns' => ['http://printer.local/'];
        yield 'internal tld' => ['http://db.internal/'];
        yield 'home.arpa' => ['http://router.home.arpa/'];
        yield 'corp' => ['http://wiki.corp/'];
    }

    #[DataProvider('internalTargets')]
    public function testInternalTargetsAreRejectedWithoutDns(string $url): void
    {
        $dns = new FakeDNSResolver();
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        $result = $security->check($url);

        self::assertFalse($result->isSafe(), $url);
        self::assertTrue($result->has(Violation::PrivateNetwork), $url . ': ' . implode('; ', $result->reasons()));
        self::assertSame([], $dns->lookups, 'check() never resolves DNS.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicTargets(): iterable
    {
        yield 'hostname' => ['https://api.example.com/webhook'];
        yield 'public ipv4' => ['https://8.8.8.8/'];
        yield 'public ipv6' => ['https://[2606:4700:4700::1111]/'];
        yield 'ipv4-mapped public' => ['https://[::ffff:8.8.8.8]/'];
    }

    #[DataProvider('publicTargets')]
    public function testPublicTargetsPassTheSyntacticCheck(string $url): void
    {
        self::assertTrue(
            (new SecurityManager(SecurityPolicy::forOutboundRequests(), new FakeDNSResolver()))->isSafeURL($url),
        );
    }

    public function testOutboundPolicyRestrictsPorts(): void
    {
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), new FakeDNSResolver());

        self::assertTrue($security->check('https://example.com:6379/')->has(Violation::PortNotAllowed));
        self::assertTrue($security->check('http://example.com:22/')->has(Violation::PortNotAllowed));
        self::assertTrue($security->isSafeURL('http://example.com:80/'));
        self::assertTrue($security->isSafeURL('https://example.com/'));
    }

    public function testIpHostsCanBeForbiddenEntirely(): void
    {
        $security = new SecurityManager((new SecurityPolicy())->withIPAddresses(false), new FakeDNSResolver());

        self::assertTrue($security->check('https://8.8.8.8/')->has(Violation::IPAddressNotAllowed));
        self::assertTrue($security->check('https://[2606:4700:4700::1111]/')->has(Violation::IPAddressNotAllowed));
        self::assertTrue($security->check('https://0x08080808/')->has(Violation::IPAddressNotAllowed));
        self::assertTrue($security->isSafeURL('https://example.com/'));
    }

    public function testCheckResolvedRejectsPublicNamesPointingInside(): void
    {
        $dns = new FakeDNSResolver([
            'internal.attacker.com' => ['10.0.0.5'],
            'metadata.attacker.com' => ['169.254.169.254'],
            'v6.attacker.com' => ['93.184.216.34', '::1'],
        ]);
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        self::assertTrue($security->isSafeURL('https://internal.attacker.com/'), 'Syntactically fine...');
        self::assertSame(
            [Violation::ResolvesToPrivateNetwork],
            $security->checkResolved('https://internal.attacker.com/')->violations(),
            '...but resolves inside.',
        );
        self::assertSame(
            [Violation::ResolvesToPrivateNetwork],
            $security->checkResolved('https://metadata.attacker.com/')->violations(),
        );
        self::assertSame(
            [Violation::ResolvesToPrivateNetwork],
            $security->checkResolved('https://v6.attacker.com/')->violations(),
            'Every A and AAAA record must be public, not just the first.',
        );
    }

    public function testCheckResolvedReturnsAddressesToPinTo(): void
    {
        $dns = new FakeDNSResolver(['api.example.com' => ['93.184.216.34', '2606:2800:220:1::248']]);
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        $result = $security->checkResolved('https://API.example.com/hook');

        self::assertTrue($result->isSafe());
        self::assertSame(['93.184.216.34', '2606:2800:220:1::248'], $result->resolvedAddresses());
        self::assertSame(['api.example.com'], $dns->lookups);
        self::assertSame(
            ['api.example.com:443:93.184.216.34', 'api.example.com:443:[2606:2800:220:1::248]'],
            $security->curlResolveEntries($result),
        );
    }

    public function testDnsRebindingIsDefeatedByPinning(): void
    {
        // First lookup answers with a public address, the next one with loopback.
        $dns = new FakeDNSResolver(['rebind.attacker.com' => [['93.184.216.34'], ['127.0.0.1']]]);
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        $first = $security->checkResolved('http://rebind.attacker.com/');
        self::assertTrue($first->isSafe());
        self::assertSame(
            ['rebind.attacker.com:80:93.184.216.34'],
            $security->curlResolveEntries($first),
            'Pin the connection to the vetted address.',
        );

        // A client that resolved the name again would get 127.0.0.1; a re-check catches it.
        self::assertSame(
            [Violation::ResolvesToPrivateNetwork],
            $security->checkResolved('http://rebind.attacker.com/')->violations(),
        );
    }

    public function testUnresolvableHosts(): void
    {
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), new FakeDNSResolver());

        $result = $security->checkResolved('https://does-not-exist.example.org/');

        self::assertSame([Violation::Unresolvable], $result->violations());
        self::assertSame([], $security->curlResolveEntries($result));
    }

    public function testIpLiteralsAreNotLookedUp(): void
    {
        $dns = new FakeDNSResolver();
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        $result = $security->checkResolved('https://[2606:4700:4700::1111]/');

        self::assertTrue($result->isSafe());
        self::assertSame(['2606:4700:4700::1111'], $result->resolvedAddresses());
        self::assertSame([], $dns->lookups);
    }

    public function testSyntacticFailuresSkipDns(): void
    {
        $dns = new FakeDNSResolver();
        $security = new SecurityManager(SecurityPolicy::forOutboundRequests(), $dns);

        self::assertTrue($security->checkResolved('http://localhost/')->has(Violation::PrivateNetwork));
        self::assertSame([], $dns->lookups);
    }

    public function testBlockedCidrAppliesToResolvedAddresses(): void
    {
        $dns = new FakeDNSResolver(['cdn.example.com' => ['203.0.113.50']]);
        $policy = SecurityPolicy::forOutboundRequests()->withPrivateNetworks()->withBlockedHosts(['203.0.113.0/24']);

        $result = (new SecurityManager($policy, $dns))->checkResolved('https://cdn.example.com/');

        self::assertSame([Violation::HostBlocked], $result->violations());
    }

    public function testPrivateNetworksCanBeAllowedForInternalTools(): void
    {
        $dns = new FakeDNSResolver(['wiki.corp' => ['10.1.2.3']]);
        $security = new SecurityManager((new SecurityPolicy())->withPrivateNetworks(), $dns);

        self::assertTrue($security->isSafeURL('http://10.1.2.3/'));
        self::assertTrue($security->checkResolved('http://wiki.corp/')->isSafe());
    }

    public function testCurlEntriesUseTheEffectivePortAndPunycode(): void
    {
        $dns = new FakeDNSResolver(['xn--bcher-kva.de' => ['93.184.216.34']]);
        $security = new SecurityManager(new SecurityPolicy(), $dns);

        $result = $security->checkResolved('https://bücher.de:8443/');

        self::assertSame(['xn--bcher-kva.de:8443:93.184.216.34'], $security->curlResolveEntries($result));
    }
}
