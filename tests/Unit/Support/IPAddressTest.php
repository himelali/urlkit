<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Support;

use Himelali\URLKit\Support\IPAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IPAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function notations(): iterable
    {
        yield 'dotted' => ['192.168.0.1', '192.168.0.1'];
        yield 'bracketed v6' => ['[2001:DB8:0:0::1]', '2001:db8::1'];
        yield 'bare v6' => ['::FFFF:127.0.0.1', '::ffff:127.0.0.1'];
        yield 'decimal' => ['2130706433', '127.0.0.1'];
        yield 'hex' => ['0x7f000001', '127.0.0.1'];
        yield 'hex parts' => ['0x7f.0x0.0x0.0x1', '127.0.0.1'];
        yield 'octal' => ['0177.0.0.01', '127.0.0.1'];
        yield 'two parts' => ['127.1', '127.0.0.1'];
        yield 'three parts' => ['10.1.256', '10.1.1.0'];
        yield 'trailing dot' => ['127.0.0.1.', '127.0.0.1'];
        yield 'empty hex' => ['0x', '0.0.0.0'];
        yield 'leading zeros hex' => ['0x00000000007f.1', '127.0.0.1'];
        yield 'max' => ['4294967295', '255.255.255.255'];
        yield 'overflow' => ['4294967296', null];
        yield 'part overflow' => ['256.1.1.1', null];
        yield 'too many parts' => ['1.2.3.4.5', null];
        yield 'hostname' => ['example.com', null];
        yield 'mixed' => ['1.example', null];
        yield 'empty part' => ['1..2', null];
        yield 'invalid octal digit' => ['09x', null];
        yield 'empty' => ['', null];
        yield 'invalid bracketed' => ['[1.2.3.4]', null];
    }

    #[DataProvider('notations')]
    public function testNormalize(string $input, ?string $expected): void
    {
        self::assertSame($expected, IPAddress::normalize($input));
        self::assertSame($expected !== null, IPAddress::isIP($input));
    }

    public function testParseWhatwgIPv4OnlyHandlesIPv4Notations(): void
    {
        self::assertSame('192.168.0.1', IPAddress::parseWhatwgIPv4('3232235521'));
        self::assertSame('10.0.0.1', IPAddress::parseWhatwgIPv4('0xa.0.0.1'));
        self::assertNull(IPAddress::parseWhatwgIPv4('::1'), 'IPv6 is handled by normalize(), not here.');
        self::assertNull(IPAddress::parseWhatwgIPv4('.'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function classifications(): iterable
    {
        yield 'public v4' => ['93.184.216.34', IPAddress::PUBLIC];
        yield 'this network' => ['0.0.0.0', IPAddress::UNSPECIFIED];
        yield 'this network range' => ['0.1.2.3', IPAddress::UNSPECIFIED];
        yield 'loopback' => ['127.0.0.1', IPAddress::LOOPBACK];
        yield 'loopback range end' => ['127.255.255.254', IPAddress::LOOPBACK];
        yield '10/8' => ['10.0.0.1', IPAddress::PRIVATE];
        yield '172.16/12 start' => ['172.16.0.0', IPAddress::PRIVATE];
        yield '172.16/12 end' => ['172.31.255.255', IPAddress::PRIVATE];
        yield 'just outside 172.16/12' => ['172.32.0.0', IPAddress::PUBLIC];
        yield '192.168/16' => ['192.168.100.1', IPAddress::PRIVATE];
        yield 'cgnat' => ['100.127.255.255', IPAddress::PRIVATE];
        yield 'link local (cloud metadata)' => ['169.254.169.254', IPAddress::LINK_LOCAL];
        yield 'multicast' => ['224.0.0.1', IPAddress::MULTICAST];
        yield 'broadcast' => ['255.255.255.255', IPAddress::RESERVED];
        yield 'documentation' => ['203.0.113.7', IPAddress::RESERVED];
        yield 'benchmarking' => ['198.19.0.1', IPAddress::RESERVED];
        yield 'v6 unspecified' => ['::', IPAddress::UNSPECIFIED];
        yield 'v6 loopback' => ['::1', IPAddress::LOOPBACK];
        yield 'v6 public' => ['2606:4700:4700::1111', IPAddress::PUBLIC];
        yield 'v6 ula' => ['fd12:3456::1', IPAddress::PRIVATE];
        yield 'v6 site local' => ['fec0::1', IPAddress::PRIVATE];
        yield 'v6 link local' => ['fe80::1', IPAddress::LINK_LOCAL];
        yield 'v6 multicast' => ['ff02::1', IPAddress::MULTICAST];
        yield 'v6 documentation' => ['2001:db8::1', IPAddress::RESERVED];
        yield 'teredo' => ['2001:0:4136:e378::1', IPAddress::RESERVED];
        yield 'mapped loopback' => ['::ffff:127.0.0.1', IPAddress::LOOPBACK];
        yield 'mapped metadata' => ['::ffff:169.254.169.254', IPAddress::LINK_LOCAL];
        yield 'mapped public' => ['::ffff:8.8.8.8', IPAddress::PUBLIC];
        yield 'compatible private' => ['::10.0.0.1', IPAddress::PRIVATE];
        yield 'nat64 private' => ['64:ff9b::192.168.0.1', IPAddress::PRIVATE];
        yield 'nat64 local use' => ['64:ff9b:1::1', IPAddress::PRIVATE];
        yield '6to4 loopback' => ['2002:7f00:1::', IPAddress::LOOPBACK];
        yield '6to4 public' => ['2002:0808:0808::1', IPAddress::PUBLIC];
        yield 'numeric alias' => ['0x7f.1', IPAddress::LOOPBACK];
        yield 'bracketed' => ['[::1]', IPAddress::LOOPBACK];
    }

    #[DataProvider('classifications')]
    public function testClassify(string $ip, string $category): void
    {
        self::assertSame($category, IPAddress::classify($ip));
    }

    public function testClassifyReturnsNullForHostnames(): void
    {
        self::assertNull(IPAddress::classify('example.com'));
    }

    public function testPredicates(): void
    {
        self::assertTrue(IPAddress::isPublic('8.8.8.8'));
        self::assertFalse(IPAddress::isPublic('example.com'));
        self::assertTrue(IPAddress::isPrivate('192.168.0.1'));
        self::assertTrue(IPAddress::isLoopback('127.0.0.2'));
        self::assertTrue(IPAddress::isLinkLocal('169.254.0.1'));
        self::assertTrue(IPAddress::isUnspecified('0.0.0.0'));
        self::assertFalse(IPAddress::isLoopback('example.com'));
    }

    public function testCidrValidation(): void
    {
        self::assertTrue(IPAddress::isValidCidr('10.0.0.0/8'));
        self::assertTrue(IPAddress::isValidCidr('10.0.0.1'));
        self::assertTrue(IPAddress::isValidCidr('fc00::/7'));
        self::assertTrue(IPAddress::isValidCidr('::/0'));
        self::assertFalse(IPAddress::isValidCidr('10.0.0.0/33'));
        self::assertFalse(IPAddress::isValidCidr('::/129'));
        self::assertFalse(IPAddress::isValidCidr('10.0.0.0/x'));
        self::assertFalse(IPAddress::isValidCidr('example.com/8'));
        self::assertFalse(IPAddress::isValidCidr('2130706433/8'));
    }

    public function testInCidr(): void
    {
        self::assertTrue(IPAddress::inCidr('10.255.0.1', '10.0.0.0/8'));
        self::assertFalse(IPAddress::inCidr('11.0.0.1', '10.0.0.0/8'));
        self::assertTrue(IPAddress::inCidr('172.31.255.255', '172.16.0.0/12'));
        self::assertFalse(IPAddress::inCidr('172.32.0.0', '172.16.0.0/12'));
        self::assertTrue(IPAddress::inCidr('192.0.2.1', '192.0.2.1'), 'A bare address matches itself.');
        self::assertFalse(IPAddress::inCidr('192.0.2.2', '192.0.2.1'));
        self::assertTrue(IPAddress::inCidr('[fd00::1]', 'fc00::/7'));
        self::assertTrue(IPAddress::inCidr('0x7f.1', '127.0.0.0/8'), 'Numeric aliases are decoded.');
        self::assertTrue(IPAddress::inCidr('::ffff:127.0.0.1', '127.0.0.0/8'), 'Embedded IPv4 is checked too.');
        self::assertTrue(IPAddress::inCidr('64:ff9b::a00:1', '10.0.0.0/8'));
        self::assertFalse(IPAddress::inCidr('10.0.0.1', 'fc00::/7'), 'Families never mix.');
        self::assertTrue(IPAddress::inCidr('8.8.8.8', '0.0.0.0/0'));
        self::assertFalse(IPAddress::inCidr('example.com', '10.0.0.0/8'));
        self::assertFalse(IPAddress::inCidr('10.0.0.1', 'invalid'));
    }

    public function testEmbeddedIPv4Address(): void
    {
        self::assertSame('127.0.0.1', IPAddress::embeddedIPv4Address('::ffff:127.0.0.1'));
        self::assertSame('192.168.0.1', IPAddress::embeddedIPv4Address('[64:ff9b::c0a8:1]'));
        self::assertSame('8.8.8.8', IPAddress::embeddedIPv4Address('2002:808:808::'));
        self::assertNull(IPAddress::embeddedIPv4Address('2001:db8::1'));
        self::assertNull(IPAddress::embeddedIPv4Address('127.0.0.1'));
        self::assertNull(IPAddress::embeddedIPv4Address('example.com'));
    }
}
