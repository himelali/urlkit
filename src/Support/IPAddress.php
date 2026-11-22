<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

/**
 * IP address parsing and classification against the IANA special-purpose address registries.
 *
 * Classification is conservative: anything that is not clearly globally routable unicast is
 * *not* public. IPv6 addresses that embed an IPv4 address (IPv4-mapped "::ffff:a.b.c.d",
 * IPv4-compatible "::a.b.c.d", NAT64 "64:ff9b::/96" and 6to4 "2002::/16") are classified by the
 * embedded IPv4 address, because that is where a connection would actually go.
 *
 * normalize() also understands the WHATWG IPv4 forms that browsers and many HTTP clients accept
 * ("2130706433", "0x7f.1", "0177.0.0.1", "127.1"), all of which mean 127.0.0.1.
 *
 * @internal
 */
final class IPAddress
{
    public const PUBLIC = 'public';
    public const PRIVATE = 'private';
    public const LOOPBACK = 'loopback';
    public const LINK_LOCAL = 'link_local';
    public const UNSPECIFIED = 'unspecified';
    public const MULTICAST = 'multicast';
    public const RESERVED = 'reserved';

    /**
     * @var array<string, list<string>>
     */
    private const IPV4_RANGES = [
        self::UNSPECIFIED => ['0.0.0.0/8'],
        self::LOOPBACK => ['127.0.0.0/8'],
        self::PRIVATE => ['10.0.0.0/8', '100.64.0.0/10', '172.16.0.0/12', '192.168.0.0/16'],
        self::LINK_LOCAL => ['169.254.0.0/16'],
        self::MULTICAST => ['224.0.0.0/4'],
        self::RESERVED => [
            '192.0.0.0/24',     // IETF protocol assignments
            '192.0.2.0/24',     // TEST-NET-1
            '192.88.99.0/24',   // 6to4 relay anycast (deprecated)
            '198.18.0.0/15',    // Benchmarking
            '198.51.100.0/24',  // TEST-NET-2
            '203.0.113.0/24',   // TEST-NET-3
            '240.0.0.0/4',      // Reserved, including 255.255.255.255
        ],
    ];

    /**
     * @var array<string, list<string>>
     */
    private const IPV6_RANGES = [
        self::UNSPECIFIED => ['::/128'],
        self::LOOPBACK => ['::1/128'],
        self::PRIVATE => ['fc00::/7', 'fec0::/10', '64:ff9b:1::/48'],
        self::LINK_LOCAL => ['fe80::/10'],
        self::MULTICAST => ['ff00::/8'],
        self::RESERVED => [
            '100::/64',         // Discard-only
            '2001::/23',        // IETF protocol assignments, including Teredo
            '2001:db8::/32',    // Documentation
            '3fff::/20',        // Documentation (RFC 9637)
            '5f00::/16',        // SRv6 SIDs
        ],
    ];

    /**
     * Canonical form of an IP host: dotted-quad IPv4, or compressed lowercase IPv6 without brackets.
     * Returns null when the host is not an IP address in any accepted notation.
     */
    public static function normalize(string $host): ?string
    {
        // WHATWG host parsing maps a domain with UTS #46 before IPv4 parsing, exactly like browsers
        // and libcurl: "１２７.０.０.１" (fullwidth) and "127。0。0。1" (ideographic dots) ARE 127.0.0.1.
        // Without ext-intl the mapping is unknown, so null is returned and callers must fail closed.
        if (preg_match('/[\x80-\xFF]/', $host) === 1) {
            $ascii = self::uts46($host);

            return $ascii === null ? null : self::normalize($ascii);
        }

        if (strlen($host) > 2 && $host[0] === '[' && str_ends_with($host, ']')) {
            $inner = substr($host, 1, -1);

            return filter_var(
                $inner,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6,
            ) === false ? null : self::compressIPv6($inner);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::compressIPv6($host);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        return self::parseWhatwgIPv4($host);
    }

    /**
     * WHATWG URL Standard IPv4 parser: 1-4 dot-separated parts in decimal, octal (leading 0)
     * or hexadecimal (0x); the last part fills the remaining bytes. A single trailing dot is allowed.
     */
    public static function parseWhatwgIPv4(string $host): ?string
    {
        $parts = explode('.', $host);
        if (count($parts) > 1 && end($parts) === '') {
            array_pop($parts);
        }

        if ($parts === [] || count($parts) > 4) {
            return null;
        }

        $numbers = [];
        foreach ($parts as $part) {
            $number = self::parseIPv4Number($part);
            if ($number === null) {
                return null;
            }
            $numbers[] = $number;
        }

        $last = array_pop($numbers);
        foreach ($numbers as $number) {
            if ($number > 255) {
                return null;
            }
        }

        if ($last >= 256 ** (4 - count($numbers))) {
            return null;
        }

        $value = $last;
        foreach ($numbers as $index => $number) {
            $value += $number * 256 ** (3 - $index);
        }

        return long2ip((int) $value) ?: null;
    }

    /**
     * One of the class constants, or null when the value is not an IP address.
     */
    public static function classify(string $host): ?string
    {
        $ip = self::normalize($host);
        if ($ip === null) {
            return null;
        }

        $binary = (string) inet_pton($ip);

        if (strlen($binary) === 16) {
            $category = self::match($binary, self::IPV6_RANGES);
            if ($category !== null) {
                return $category;
            }

            $embedded = self::embeddedIPv4($binary);
            if ($embedded !== null) {
                return self::match($embedded, self::IPV4_RANGES) ?? self::PUBLIC;
            }

            // Only 2000::/3 is allocated as global unicast; everything else is not public.
            return self::inRange($binary, '2000::/3') ? self::PUBLIC : self::RESERVED;
        }

        return self::match($binary, self::IPV4_RANGES) ?? self::PUBLIC;
    }

    public static function isIP(string $host): bool
    {
        return self::normalize($host) !== null;
    }

    public static function isPublic(string $host): bool
    {
        return self::classify($host) === self::PUBLIC;
    }

    /**
     * RFC 1918, carrier-grade NAT (100.64/10), IPv6 unique-local and deprecated site-local ranges.
     */
    public static function isPrivate(string $host): bool
    {
        return self::classify($host) === self::PRIVATE;
    }

    public static function isLoopback(string $host): bool
    {
        return self::classify($host) === self::LOOPBACK;
    }

    public static function isLinkLocal(string $host): bool
    {
        return self::classify($host) === self::LINK_LOCAL;
    }

    public static function isUnspecified(string $host): bool
    {
        return self::classify($host) === self::UNSPECIFIED;
    }

    /**
     * The IPv4 address embedded in an IPv6 address (mapped, compatible, NAT64, 6to4), as a dotted quad.
     */
    public static function embeddedIPv4Address(string $host): ?string
    {
        $ip = self::normalize($host);
        $binary = $ip === null ? null : (string) inet_pton($ip);

        if ($binary === null || strlen($binary) !== 16) {
            return null;
        }

        $embedded = self::embeddedIPv4($binary);

        return $embedded === null ? null : (string) inet_ntop($embedded);
    }

    /**
     * Whether a CIDR block ("10.0.0.0/8", "fe80::/10") or single address ("192.0.2.1") is valid.
     */
    public static function isValidCidr(string $cidr): bool
    {
        [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, null);

        if (filter_var($network, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($bits === null) {
            return true;
        }

        $max = str_contains((string) $network, ':') ? 128 : 32;

        return preg_match('/^\d{1,3}$/D', $bits) === 1 && (int) $bits <= $max;
    }

    /**
     * Whether the address lies in the CIDR block (a bare address matches only itself).
     * An IPv6 address that embeds an IPv4 address (mapped, compatible, NAT64, 6to4) also matches
     * IPv4 blocks containing the embedded address, so "::ffff:127.0.0.1" is inside "127.0.0.0/8".
     */
    public static function inCidr(string $host, string $cidr): bool
    {
        $ip = self::normalize($host);
        if ($ip === null || !self::isValidCidr($cidr)) {
            return false;
        }

        if (!str_contains($cidr, '/')) {
            $cidr .= str_contains($cidr, ':') ? '/128' : '/32';
        }

        $binary = (string) inet_pton($ip);
        if (self::inRange($binary, $cidr)) {
            return true;
        }

        $embedded = strlen($binary) === 16 ? self::embeddedIPv4($binary) : null;

        return $embedded !== null && self::inRange($embedded, $cidr);
    }
    /**
     * UTS #46 (non-transitional) mapping of a host, as WHATWG clients apply it; null without ext-intl
     * or for hosts that cannot be mapped.
     */
    public static function uts46(string $host): ?string
    {
        if (!function_exists('idn_to_ascii')) {
            return null;
        }

        $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false || $ascii === '' ? null : strtolower($ascii);
    }

    private static function compressIPv6(string $ip): string
    {
        return strtolower((string) inet_ntop((string) inet_pton($ip)));
    }

    private static function parseIPv4Number(string $part): ?int
    {
        if ($part === '') {
            return null;
        }

        if (preg_match('/^0[xX]([0-9A-Fa-f]*)$/D', $part, $m) === 1) {
            $digits = ltrim($m[1], '0');

            return strlen($digits) > 8 ? null : (int) hexdec($digits === '' ? '0' : $digits);
        }

        if (preg_match('/^0([0-7]+)$/D', $part, $m) === 1) {
            $digits = ltrim($m[1], '0');

            return strlen($digits) > 11 ? null : (int) octdec($digits === '' ? '0' : $digits);
        }

        if (preg_match('/^\d+$/D', $part) === 1) {
            $digits = ltrim($part, '0');

            return strlen($digits) > 10 ? null : (int) ($digits === '' ? '0' : $digits);
        }

        return null;
    }

    /**
     * @param string $binary 16-byte IPv6 address
     */
    private static function embeddedIPv4(string $binary): ?string
    {
        $prefix12 = substr($binary, 0, 12);

        if (
            $prefix12 === str_repeat("\0", 10) . "\xFF\xFF"           // ::ffff:0:0/96 mapped
            || $prefix12 === str_repeat("\0", 8) . "\xFF\xFF\0\0"    // ::ffff:0:0:0/96 SIIT (RFC 7915)
            || $prefix12 === str_repeat("\0", 12)                    // ::/96 compatible (deprecated)
            || $prefix12 === "\x00\x64\xFF\x9B" . str_repeat("\0", 8) // 64:ff9b::/96 NAT64
        ) {
            return substr($binary, 12, 4);
        }

        if (str_starts_with($binary, "\x20\x02")) {                  // 2002::/16 6to4
            return substr($binary, 2, 4);
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $ranges
     */
    private static function match(string $binary, array $ranges): ?string
    {
        foreach ($ranges as $category => $cidrs) {
            foreach ($cidrs as $cidr) {
                if (self::inRange($binary, $cidr)) {
                    return $category;
                }
            }
        }

        return null;
    }

    private static function inRange(string $binary, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $networkBinary = (string) inet_pton($network);
        $bits = (int) $bits;

        if (strlen($binary) !== strlen($networkBinary)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        if (strncmp($binary, $networkBinary, $bytes) !== 0) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($binary[$bytes]) & $mask) === (ord($networkBinary[$bytes]) & $mask);
    }
}
