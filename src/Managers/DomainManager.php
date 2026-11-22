<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Support\PublicSuffixList;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Hostname and domain operations.
 *
 * Terminology (example: "https://shop.eu.example.co.uk/"):
 *  - hostname:           "shop.eu.example.co.uk"
 *  - public suffix:      "co.uk"          (Public Suffix List)
 *  - registrable domain: "example.co.uk"  (public suffix + one label; also called root domain)
 *  - subdomain:          "shop.eu"
 *  - TLD:                "uk"             (the last label; not the same as the public suffix)
 *
 * Input may be a URL with an authority ("https://host/...", "//host") or a bare host
 * ("example.com", "127.0.0.1", "[::1]", "::1"). Anything else yields null.
 * Results are in normalized ASCII form: lowercase, punycode, without a trailing dot.
 * Methods that return null or false never throw for invalid input.
 */
final class DomainManager
{
    public function __construct(private readonly PublicSuffixList $publicSuffixList = new PublicSuffixList())
    {
    }

    /**
     * The host of a URL, or a bare host, as a Domain. Null when there is no valid host.
     */
    public function domainOf(string|Stringable|URLComponents $urlOrHost): ?Domain
    {
        if ($urlOrHost instanceof URLComponents) {
            return $urlOrHost->domain();
        }

        $value = (string) $urlOrHost;

        if (str_contains($value, '://') || str_starts_with($value, '//')) {
            try {
                return URLComponents::fromString($value)->domain();
            } catch (InvalidURLException) {
                return null;
            }
        }

        return Domain::tryFrom($value);
    }

    /**
     * Normalized hostname; IP addresses are returned without brackets in canonical notation.
     */
    public function extractHostname(string|Stringable|URLComponents $urlOrHost): ?string
    {
        $domain = $this->domainOf($urlOrHost);
        if ($domain === null) {
            return null;
        }

        if ($domain->isIP()) {
            return IPAddress::normalize($domain->value());
        }

        return $this->normalized($domain);
    }

    /**
     * The registrable domain ("example.co.uk"). Null for IP addresses, public suffixes and invalid input.
     *
     * @param bool $includePrivate Also apply PRIVATE-section rules (e.g. "github.io"); browsers do
     */
    public function extractDomain(string|Stringable|URLComponents $urlOrHost, bool $includePrivate = true): ?string
    {
        $host = $this->hostnameOnly($urlOrHost);

        return $host === null ? null : $this->publicSuffixList->registrableDomain($host, $includePrivate);
    }

    /**
     * Alias of extractDomain().
     */
    public function extractRootDomain(string|Stringable|URLComponents $urlOrHost, bool $includePrivate = true): ?string
    {
        return $this->extractDomain($urlOrHost, $includePrivate);
    }

    /**
     * Labels left of the registrable domain ("shop.eu"), or null when there are none.
     */
    public function extractSubdomain(string|Stringable|URLComponents $urlOrHost, bool $includePrivate = true): ?string
    {
        $host = $this->hostnameOnly($urlOrHost);

        return $host === null ? null : $this->publicSuffixList->subdomain($host, $includePrivate);
    }

    /**
     * The public suffix ("co.uk", or "github.io" with private rules).
     */
    public function extractPublicSuffix(
        string|Stringable|URLComponents $urlOrHost,
        bool $includePrivate = true,
    ): ?string {
        $host = $this->hostnameOnly($urlOrHost);

        return $host === null ? null : $this->publicSuffixList->publicSuffix($host, $includePrivate);
    }

    /**
     * The top-level domain: the last label ("uk" for "example.co.uk"). Null for IP addresses.
     */
    public function extractTLD(string|Stringable|URLComponents $urlOrHost): ?string
    {
        $host = $this->hostnameOnly($urlOrHost);

        return $host === null ? null : substr((string) strrchr('.' . $host, '.'), 1);
    }

    /**
     * The IP address a WHATWG-compliant client would connect to, in canonical notation.
     * Numeric hosts are decoded ("2130706433" gives "127.0.0.1"). Null for hostnames.
     */
    public function extractIPAddress(string|Stringable|URLComponents $urlOrHost): ?string
    {
        $domain = $this->domainOf($urlOrHost);

        return $domain === null ? null : IPAddress::normalize($domain->value());
    }

    /**
     * Normalizes a bare host.
     *
     * @throws InvalidURLException when the value is not a valid host
     * @throws URLException        when the host contains Unicode and ext-intl is not installed
     */
    public function normalizeDomain(string $host): string
    {
        $domain = Domain::fromString($host);

        return $domain->isIP() ? (string) IPAddress::normalize($domain->value()) : $domain->normalized();
    }

    /**
     * Whether both share the same registrable domain ("a.example.com" and "b.example.com").
     * Hosts without a registrable domain (IP addresses, "localhost") must match exactly.
     */
    public function compareDomain(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        $first = $this->extractDomain($a) ?? $this->extractHostname($a);
        $second = $this->extractDomain($b) ?? $this->extractHostname($b);

        return $first !== null && $first === $second;
    }

    /**
     * Whether both have exactly the same (normalized) host.
     */
    public function isSameHost(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        $first = $this->extractHostname($a);

        return $first !== null && $first === $this->extractHostname($b);
    }

    public function isSubdomainOf(string|Stringable|URLComponents $urlOrHost, string $parent): bool
    {
        $domain = $this->domainOf($urlOrHost);
        $parentDomain = Domain::tryFrom($parent);

        try {
            return $domain !== null && $parentDomain !== null && $domain->isSubdomainOf($parentDomain);
        } catch (URLException) {
            return false;
        }
    }

    public function isPublicSuffix(string|Stringable|URLComponents $urlOrHost, bool $includePrivate = true): bool
    {
        $host = $this->hostnameOnly($urlOrHost);

        return $host !== null && $this->publicSuffixList->isPublicSuffix($host, $includePrivate);
    }

    /**
     * Whether the host is an IP address in a private range (RFC 1918, CGNAT, IPv6 ULA, site-local).
     * Loopback and link-local addresses are classified separately and return false here.
     */
    public function isPrivateIPAddress(string|Stringable|URLComponents $urlOrHost): bool
    {
        $ip = $this->extractIPAddress($urlOrHost);

        return $ip !== null && IPAddress::isPrivate($ip);
    }

    /**
     * Whether the host is a globally routable unicast IP address.
     */
    public function isPublicIPAddress(string|Stringable|URLComponents $urlOrHost): bool
    {
        $ip = $this->extractIPAddress($urlOrHost);

        return $ip !== null && IPAddress::isPublic($ip);
    }

    /**
     * @throws InvalidURLException when the value is not a valid host
     * @throws URLException        when ext-intl is required but not installed
     */
    public function toPunycode(string $host): string
    {
        return Domain::fromString($host)->toAscii();
    }

    /**
     * @throws InvalidURLException when the value is not a valid host
     * @throws URLException        when ext-intl is required but not installed
     */
    public function toUnicode(string $host): string
    {
        return Domain::fromString($host)->toUnicode();
    }

    /**
     * Normalized hostname, excluding IP addresses and numeric hosts.
     */
    private function hostnameOnly(string|Stringable|URLComponents $urlOrHost): ?string
    {
        $domain = $this->domainOf($urlOrHost);

        if ($domain === null || !$domain->isHostname() || $domain->isNumeric()) {
            return null;
        }

        return $this->normalized($domain);
    }

    private function normalized(Domain $domain): ?string
    {
        try {
            return $domain->normalized();
        } catch (URLException) {
            return null; // Unicode hostname without ext-intl.
        }
    }
}
