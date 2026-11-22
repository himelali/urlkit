<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\IPAddress;
use JsonSerializable;
use Stringable;

/**
 * Immutable host: a DNS hostname, an IPv4 address or an IPv6 address.
 *
 * This class deals with *hostnames* ("shop.example.co.uk"). It deliberately does not guess the
 * registrable domain ("example.co.uk"): that requires the Public Suffix List and is handled
 * separately. tld() is simply the last label, which is not the same as the public suffix.
 *
 * Hostname rules: labels of letters, digits, "-" and "_" (no leading/trailing "-"), at most 63
 * bytes per label and 253 bytes in total, one optional trailing dot. Unicode labels are accepted;
 * when ext-intl is installed they are validated with UTS #46 (non-transitional) processing.
 */
final readonly class Domain implements Stringable, JsonSerializable
{
    private const TYPE_HOSTNAME = 'hostname';
    private const TYPE_IPV4 = 'ipv4';
    private const TYPE_IPV6 = 'ipv6';

    /**
     * @param self::TYPE_* $type
     */
    private function __construct(
        private string $value,
        private string $type,
    ) {
    }

    /**
     * @param string $host A hostname, an IPv4 address, or an IPv6 address with or without brackets
     *
     * @throws InvalidURLException
     */
    public static function fromString(string $host): self
    {
        $inner = strlen($host) > 2 && $host[0] === '[' && str_ends_with($host, ']') ? substr($host, 1, -1) : null;

        if ($inner !== null) {
            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw InvalidURLException::forComponent('host', $host, 'it is not a valid IPv6 address');
            }

            return new self($host, self::TYPE_IPV6);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return new self('[' . $host . ']', self::TYPE_IPV6);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return new self($host, self::TYPE_IPV4);
        }

        if (!self::isValidHostname($host)) {
            throw InvalidURLException::forComponent('host', $host, 'it is not a valid hostname');
        }

        return new self($host, self::TYPE_HOSTNAME);
    }

    public static function tryFrom(string $host): ?self
    {
        try {
            return self::fromString($host);
        } catch (InvalidURLException) {
            return null;
        }
    }

    /**
     * The host as given. IPv6 addresses are always bracketed ("[::1]"), as in a URL.
     */
    public function value(): string
    {
        return $this->value;
    }

    public function isHostname(): bool
    {
        return $this->type === self::TYPE_HOSTNAME;
    }

    public function isIP(): bool
    {
        return $this->type !== self::TYPE_HOSTNAME;
    }

    public function isIPv4(): bool
    {
        return $this->type === self::TYPE_IPV4;
    }

    public function isIPv6(): bool
    {
        return $this->type === self::TYPE_IPV6;
    }

    /**
     * The bare IP address (IPv6 without brackets), or null for hostnames.
     */
    public function ip(): ?string
    {
        return match ($this->type) {
            self::TYPE_IPV4 => $this->value,
            self::TYPE_IPV6 => substr($this->value, 1, -1),
            default => null,
        };
    }

    /**
     * Whether a WHATWG-compliant client (browsers, and many HTTP libraries) would interpret this
     * hostname as an IPv4 address, e.g. "2130706433", "0x7f.1" or "127.1" (all 127.0.0.1).
     *
     * Such hosts are not dotted-decimal IPv4 addresses, so isIPv4() is false, but security checks
     * must treat them as IP addresses rather than names.
     */
    public function isNumeric(): bool
    {
        if ($this->type !== self::TYPE_HOSTNAME) {
            return false;
        }

        // Judge the host the way a client sees it: after UTS #46 mapping, fullwidth digits and
        // ideographic dots are ASCII. Without ext-intl a Unicode host cannot be judged here.
        $value = preg_match('/[\x80-\xFF]/', $this->value) === 1 ? IPAddress::uts46($this->value) : $this->value;
        if ($value === null) {
            return false;
        }

        $labels = explode('.', rtrim($value, '.'));
        $last = $labels[count($labels) - 1];

        return preg_match('/^(?:\d+|0[xX][0-9A-Fa-f]*)$/D', $last) === 1;
    }

    public function isLocalhost(): bool
    {
        $normalized = $this->normalized();

        return $normalized === 'localhost' || str_ends_with($normalized, '.localhost');
    }

    /**
     * Comparable form: lowercase, ASCII (punycode) for IDNs, without a trailing dot.
     * IPv6 addresses are compressed and lowercased ("[2001:db8::1]").
     *
     * @throws URLException when the hostname contains Unicode and ext-intl is not installed
     */
    public function normalized(): string
    {
        return match ($this->type) {
            self::TYPE_IPV4 => $this->value,
            self::TYPE_IPV6 => '[' . strtolower(
                (string) inet_ntop((string) inet_pton(substr($this->value, 1, -1))),
            ) . ']',
            default => strtolower(rtrim($this->toAscii(), '.')),
        };
    }

    /**
     * The ASCII (punycode) form of a hostname; IP addresses are returned unchanged.
     *
     * @throws URLException when the hostname contains Unicode and ext-intl is not installed
     */
    public function toAscii(): string
    {
        if ($this->type !== self::TYPE_HOSTNAME || self::isAscii($this->value)) {
            return $this->value;
        }

        $trailingDot = str_ends_with($this->value, '.');
        $ascii = self::idnToAscii($trailingDot ? substr($this->value, 0, -1) : $this->value)
            ?? throw InvalidURLException::forComponent(
                'host',
                $this->value,
                'it is not a valid internationalized domain name',
            );

        return $trailingDot ? $ascii . '.' : $ascii;
    }

    /**
     * The Unicode form of a punycode hostname ("xn--bcher-kva.de" gives "bücher.de").
     *
     * @throws URLException when the hostname contains punycode labels and ext-intl is not installed
     */
    public function toUnicode(): string
    {
        if ($this->type !== self::TYPE_HOSTNAME || stripos($this->value, 'xn--') === false) {
            return $this->value;
        }

        if (!function_exists('idn_to_utf8')) {
            throw URLException::missingExtension('intl', 'converting punycode hostnames to Unicode');
        }

        $unicode = idn_to_utf8($this->value, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return $unicode === false
            ? throw InvalidURLException::forComponent('host', $this->value, 'it contains invalid punycode')
            : $unicode;
    }

    /**
     * Lowercase labels of a hostname (empty for IP addresses).
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return $this->type === self::TYPE_HOSTNAME ? explode('.', $this->normalized()) : [];
    }

    /**
     * The last label of a hostname ("uk" for "example.co.uk"), or null for IP addresses.
     * This is the top-level domain, which is not necessarily the public suffix ("co.uk").
     */
    public function tld(): ?string
    {
        $labels = $this->labels();

        return $labels === [] ? null : $labels[count($labels) - 1];
    }

    /**
     * Whether this hostname is a strict subdomain of the given one ("a.example.com" of "example.com").
     */
    public function isSubdomainOf(self|string $parent): bool
    {
        $parent = $parent instanceof self ? $parent : self::fromString($parent);

        return $this->isHostname()
            && $parent->isHostname()
            && str_ends_with($this->normalized(), '.' . $parent->normalized());
    }

    /**
     * Equality of the normalized forms: case, IDN encoding, IPv6 notation and a trailing dot are ignored.
     */
    public function equals(self|string $other): bool
    {
        $other = $other instanceof self ? $other : self::tryFrom($other);

        return $other !== null && $this->normalized() === $other->normalized();
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    private static function isValidHostname(string $host): bool
    {
        $name = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

        if ($name === '' || preg_match('//u', $name) !== 1) {
            return false;
        }

        if (!self::isAscii($name)) {
            if (function_exists('idn_to_ascii')) {
                $ascii = self::idnToAscii($name);
                if ($ascii === null) {
                    return false;
                }
                $name = $ascii;
            } elseif (preg_match('/^[\p{L}\p{M}\p{N}_.\-]+$/uD', $name) !== 1) {
                return false;
            }
        }

        if (strlen($name) > 253) {
            return false;
        }

        foreach (explode('.', $name) as $label) {
            if (!self::isAscii($label)) {
                continue; // Only reachable without ext-intl; the character class was checked above.
            }
            if ($label === '' || strlen($label) > 63 || preg_match('/^(?!-)[A-Za-z0-9_\-]+(?<!-)$/D', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function idnToAscii(string $host): ?string
    {
        if (!function_exists('idn_to_ascii')) {
            throw URLException::missingExtension('intl', 'internationalized domain names');
        }

        $ascii = idn_to_ascii(
            $host,
            IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ,
            INTL_IDNA_VARIANT_UTS46,
        );

        return $ascii === false || $ascii === '' ? null : $ascii;
    }

    private static function isAscii(string $value): bool
    {
        return preg_match('/^[\x00-\x7F]*$/D', $value) === 1;
    }
}
