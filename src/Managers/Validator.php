<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\Origin;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Syntax-level validation and URL predicates.
 *
 * This is NOT a security check: "javascript:alert(1)" is a valid URL. Use the security layer to
 * decide whether a URL is safe to follow, fetch or redirect to.
 *
 * Every method returns false for input that cannot be parsed; none of them throws.
 */
final class Validator
{
    /**
     * Schemes considered transport-secure by isSecure().
     *
     * @var list<string>
     */
    public const SECURE_SCHEMES = ['https', 'wss', 'ftps'];

    public function __construct(private readonly DomainManager $domains = new DomainManager())
    {
    }

    /**
     * A valid absolute URL: it parses, has a scheme, and for http, https, ws, wss and ftp the host
     * is a valid hostname or IP address (stricter than the RFC reg-name syntax).
     *
     * @param list<string>|null $schemes Optional allowlist (case-insensitive)
     */
    public function isValid(string|Stringable|URLComponents $url, ?array $schemes = null): bool
    {
        $components = $this->tryParse($url);
        $scheme = $components?->scheme();

        if ($components === null || $scheme === null) {
            return false;
        }

        if ($schemes !== null && !in_array(strtolower($scheme), array_map(strtolower(...), $schemes), true)) {
            return false;
        }

        $host = $components->host();
        if (Syntax::requiresHost($scheme) && ($host === null || Domain::tryFrom($host) === null)) {
            return false;
        }

        return true;
    }

    /**
     * Any syntactically valid URI reference, absolute or relative ("/path", "?q", "../a").
     */
    public function isValidReference(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url) !== null;
    }

    public function isAbsolute(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url)?->isAbsolute() ?? false;
    }

    public function isRelative(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url)?->isRelative() ?? false;
    }

    /**
     * Scheme is https, wss or ftps.
     */
    public function isSecure(string|Stringable|URLComponents $url): bool
    {
        return in_array($this->scheme($url), self::SECURE_SCHEMES, true);
    }

    /**
     * Scheme is exactly "http" (not https).
     */
    public function isHTTP(string|Stringable|URLComponents $url): bool
    {
        return $this->scheme($url) === 'http';
    }

    public function isHTTPS(string|Stringable|URLComponents $url): bool
    {
        return $this->scheme($url) === 'https';
    }

    /**
     * Whether the URL points to a different host than $base. Relative references are internal,
     * except network-path references with an empty host ("///evil.com"), which browsers treat as
     * pointing to "evil.com" and which are therefore reported as external.
     * Subdomains are external; compare with isSameDomain() for registrable-domain semantics.
     */
    public function isExternal(string|Stringable|URLComponents $url, string|Stringable|URLComponents $base): bool
    {
        $components = $this->tryParse($url);
        $baseComponents = $this->tryParse($base);

        if ($components === null || $baseComponents === null) {
            return false;
        }

        $host = $components->host();
        if ($host === null) {
            return false;
        }

        if ($host === '') {
            return $components->scheme() === null;
        }

        return !$this->domains->isSameHost($components, $baseComponents);
    }

    /**
     * The inverse of isExternal() for parseable input.
     */
    public function isInternal(string|Stringable|URLComponents $url, string|Stringable|URLComponents $base): bool
    {
        return $this->isValidReference($url) && $this->isValidReference($base) && !$this->isExternal($url, $base);
    }

    /**
     * Same normalized host.
     */
    public function isSameHost(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        return $this->domains->isSameHost($a, $b);
    }

    /**
     * Same registrable domain (Public Suffix List): "a.example.co.uk" and "b.example.co.uk" are,
     * "a.github.io" and "b.github.io" are not.
     */
    public function isSameDomain(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        return $this->domains->compareDomain($a, $b);
    }

    /**
     * Same scheme, host and effective port (RFC 6454).
     */
    public function isSameOrigin(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        $first = $this->origin($a);
        $second = $this->origin($b);

        return $first !== null && $second !== null && $first->equals($second);
    }

    /**
     * Whether the URL has a query, or (with $key) a specific query parameter.
     */
    public function hasQuery(string|Stringable|URLComponents $url, ?string $key = null): bool
    {
        $components = $this->tryParse($url);

        if ($components === null || !$components->hasQuery()) {
            return false;
        }

        return $key === null || $components->toQuery()->has($key);
    }

    public function hasFragment(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url)?->hasFragment() ?? false;
    }

    /**
     * Whether an explicit port is present (a default port written out counts).
     */
    public function hasPort(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url)?->hasPort() ?? false;
    }

    public function hasCredentials(string|Stringable|URLComponents $url): bool
    {
        return $this->tryParse($url)?->hasCredentials() ?? false;
    }

    /**
     * Whether the path ends in a file extension; optionally one of the given ones (case-insensitive).
     *
     * @param string|list<string>|null $extensions
     */
    public function hasExtension(string|Stringable|URLComponents $url, string|array|null $extensions = null): bool
    {
        $extension = $this->tryParse($url)?->toPath()->extension();

        if ($extension === null) {
            return false;
        }

        if ($extensions === null) {
            return true;
        }

        $wanted = array_map(static fn (string $e): string => strtolower(ltrim($e, '.')), (array) $extensions);

        return in_array(strtolower($extension), $wanted, true);
    }

    /**
     * Whether the host refers to the local machine: "localhost" names (RFC 6761), loopback
     * addresses and the unspecified address (0.0.0.0, ::). Accepts a URL or a bare host.
     */
    public function isLocal(string|Stringable|URLComponents $urlOrHost): bool
    {
        $domain = $this->domains->domainOf($urlOrHost);
        if ($domain === null) {
            return false;
        }

        if ($domain->isHostname() && !$domain->isNumeric()) {
            return $this->isLocalhostName($domain);
        }

        $category = IPAddress::classify($domain->value());

        return $category === IPAddress::LOOPBACK || $category === IPAddress::UNSPECIFIED;
    }

    /**
     * Loopback IP address (127.0.0.0/8, ::1, including IPv4-mapped and numeric forms) or a
     * "localhost" name. Accepts a URL or a bare host.
     */
    public function isLoopback(string|Stringable|URLComponents $urlOrHost): bool
    {
        $domain = $this->domains->domainOf($urlOrHost);
        if ($domain === null) {
            return false;
        }

        if ($domain->isHostname() && !$domain->isNumeric()) {
            return $this->isLocalhostName($domain);
        }

        return IPAddress::isLoopback($domain->value());
    }

    /**
     * Dotted-decimal IPv4 host. Numeric aliases such as "2130706433" are not IPv4 literals.
     */
    public function isIPv4(string|Stringable|URLComponents $urlOrHost): bool
    {
        return $this->domains->domainOf($urlOrHost)?->isIPv4() ?? false;
    }

    public function isIPv6(string|Stringable|URLComponents $urlOrHost): bool
    {
        return $this->domains->domainOf($urlOrHost)?->isIPv6() ?? false;
    }

    private function isLocalhostName(Domain $domain): bool
    {
        try {
            return $domain->isLocalhost();
        } catch (URLException) {
            return false;
        }
    }

    private function origin(string|Stringable|URLComponents $url): ?Origin
    {
        try {
            return $this->tryParse($url)?->origin();
        } catch (URLException) {
            return null;
        }
    }

    private function scheme(string|Stringable|URLComponents $url): ?string
    {
        $scheme = $this->tryParse($url)?->scheme();

        return $scheme === null ? null : strtolower($scheme);
    }

    private function tryParse(string|Stringable|URLComponents $url): ?URLComponents
    {
        try {
            return URLComponents::from($url);
        } catch (URLException) {
            return null;
        }
    }
}
