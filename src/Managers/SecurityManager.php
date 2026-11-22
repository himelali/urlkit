<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Contracts\DNSResolverInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeDNSResolver;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Security checks on URLs. Syntax validity (Validator) is a prerequisite, never a guarantee:
 * "javascript:alert(1)" is a valid URL and an unsafe one.
 *
 * check() and everything built on it are purely syntactic and never perform network access.
 * checkResolved() is the only method that resolves DNS, and only when called explicitly.
 *
 * SSRF: a syntactic check cannot protect against SSRF on its own. A hostname can resolve to an
 * internal address, and can resolve differently on the next lookup (DNS rebinding). For URLs the
 * server will fetch:
 *  1. call checkResolved() and reject the URL unless it is safe;
 *  2. connect ONLY to SecurityResult::resolvedAddresses() (e.g. CURLOPT_RESOLVE with
 *     curlResolveEntries()), never let the HTTP client resolve the name again;
 *  3. disable automatic redirects and run every Location target through steps 1 and 2.
 * URLKit cannot enforce steps 2 and 3, because it does not perform the request.
 */
final class SecurityManager
{
    /**
     * Special-use and never-delegated names that do not resolve on the public internet
     * (RFC 6761, RFC 6762, RFC 8375, ICANN name-collision and private-use decisions).
     *
     * @var list<string>
     */
    public const NON_PUBLIC_SUFFIXES = [
        'localhost', 'localdomain', 'local', 'internal', 'home.arpa', 'test', 'invalid', 'example',
        'onion', 'alt', 'in-addr.arpa', 'ip6.arpa', 'home', 'corp', 'mail', 'lan', 'intranet',
    ];

    public function __construct(
        private readonly SecurityPolicy $policy = new SecurityPolicy(),
        private readonly DNSResolverInterface $dns = new NativeDNSResolver(),
        private readonly DomainManager $domains = new DomainManager(),
    ) {
    }

    /**
     * The default policy used when none is passed.
     */
    public function policy(): SecurityPolicy
    {
        return $this->policy;
    }

    /**
     * Checks a URL against a policy and reports every violation. No network access.
     */
    public function check(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): SecurityResult
    {
        $policy ??= $this->policy;
        $input = $url instanceof URLComponents ? $url->toString() : (string) $url;

        if (strlen($input) > $policy->maxLength) {
            return new SecurityResult($input, null, [Violation::TooLong]);
        }

        try {
            $components = URLComponents::from($url instanceof URLComponents ? $url : $input);
        } catch (InvalidURLException) {
            return new SecurityResult($input, null, [Violation::InvalidURL]);
        }

        $violations = [];
        $scheme = $components->scheme() === null ? null : strtolower($components->scheme());
        $host = $components->host();

        if ($scheme === null) {
            if (!$policy->allowRelative) {
                $violations[] = Violation::RelativeNotAllowed;
            }
        } elseif (!in_array($scheme, $policy->allowedSchemes, true)) {
            $violations[] = Violation::SchemeNotAllowed;
        }

        // "//host" and "///host" are relative references, but browsers send them to a host.
        if (
            ($host === '' && ($scheme === null || Syntax::requiresHost($scheme)))
            || ($host === null && Syntax::requiresHost($scheme))
        ) {
            $violations[] = Violation::MissingHost;
        }

        if ($components->hasCredentials() && !$policy->allowCredentials) {
            $violations[] = Violation::Credentials;
        }

        $port = $components->effectivePort();
        if (
            $host !== null
            && $policy->allowedPorts !== null
            && ($port === null || !in_array($port, $policy->allowedPorts, true))
        ) {
            $violations[] = Violation::PortNotAllowed;
        }

        if ($host !== null && $host !== '') {
            array_push($violations, ...$this->hostViolations($host, $policy));
        }

        // C0 controls and DEL, C1 controls (%C2%80-%C2%9F, e.g. NEL) and U+2028/U+2029 line separators.
        if (
            $policy->rejectEncodedControlCharacters
            && preg_match('/%(?:[01][0-9A-Fa-f]|7[Ff])|%[Cc]2%[89][0-9A-Fa-f]|%[Ee]2%80%[Aa][89]/', $input) === 1
        ) {
            $violations[] = Violation::EncodedControlCharacters;
        }

        return new SecurityResult($input, $components, $violations);
    }

    public function isSafeURL(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): bool
    {
        return $this->check($url, $policy)->isSafe();
    }

    /**
     * The URL if it is safe, otherwise $fallback.
     */
    public function safeURL(
        string|Stringable|URLComponents $url,
        ?string $fallback = null,
        ?SecurityPolicy $policy = null,
    ): ?string {
        $result = $this->check($url, $policy);

        return $result->isSafe() ? $result->components()?->toString() : $fallback;
    }

    /**
     * @throws UnsafeURLException listing every violation
     */
    public function assertSafe(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): URLComponents
    {
        $result = $this->check($url, $policy);
        $components = $result->components();

        if (!$result->isSafe() || $components === null) {
            throw UnsafeURLException::fromResult($result);
        }

        return $components;
    }

    /**
     * check() plus DNS resolution of the host. Every resolved IPv4 and IPv6 address must be public
     * (unless the policy allows private networks) and must not match a blocked host pattern.
     * IP-literal hosts are not looked up.
     *
     * A safe result is only safe if the caller connects to resolvedAddresses() and nothing else
     * (see the class documentation).
     */
    public function checkResolved(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): SecurityResult
    {
        $policy ??= $this->policy;
        $result = $this->check($url, $policy);
        $components = $result->components();
        $host = $components?->host();

        if (!$result->isSafe() || $components === null || $host === null || $host === '') {
            return $result;
        }

        $literal = IPAddress::normalize($host);
        $addresses = $literal !== null ? [$literal] : $this->resolve($host);

        $violations = [];
        if ($addresses === []) {
            $violations[] = Violation::Unresolvable;
        }

        foreach ($addresses as $address) {
            if (
                !$policy->allowPrivateNetworks
                && !IPAddress::isPublic($address)
                && !in_array(Violation::ResolvesToPrivateNetwork, $violations, true)
            ) {
                $violations[] = Violation::ResolvesToPrivateNetwork;
            }
            if (
                $this->matchesPatterns($address, $policy->blockedHosts)
                && !in_array(Violation::HostBlocked, $violations, true)
            ) {
                $violations[] = Violation::HostBlocked;
            }
        }

        return new SecurityResult($result->url(), $components, $violations, $addresses);
    }

    /**
     * CURLOPT_RESOLVE entries ("host:port:address") that pin a request to the vetted addresses of a
     * safe checkResolved() result. IPv6 addresses are bracketed. Empty for unsafe results.
     *
     * @return list<string>
     */
    public function curlResolveEntries(SecurityResult $result): array
    {
        return $this->connectionTarget($result)?->curlResolveEntries() ?? [];
    }

    /**
     * The URL, ASCII host, effective port and vetted addresses of a safe checkResolved() result,
     * or null when the result is unsafe or has no resolved addresses.
     */
    public function connectionTarget(SecurityResult $result): ?ConnectionTarget
    {
        $components = $result->components();
        $host = $components?->host();
        $port = $components?->effectivePort();
        $addresses = $result->resolvedAddresses();

        if (
            !$result->isSafe()
            || $components === null
            || $host === null
            || $host === ''
            || $port === null
            || $addresses === []
        ) {
            return null;
        }

        // The URL handed to the transport uses exactly the pinned name: canonical IP for IP hosts,
        // otherwise the lowercase ASCII (punycode) name without a trailing dot. A client given another
        // spelling ("host.", a Unicode name it maps differently) would not match the pin and would
        // resolve the name itself.
        $literal = IPAddress::normalize($host);
        $name = $literal !== null
            ? (str_contains($literal, ':') ? '[' . $literal . ']' : $literal)
            : strtolower(rtrim($this->asciiHost($host) ?? '', '.'));

        if ($name === '') {
            return null;
        }

        $url = $components->withHost($name)->withoutFragment()->toString();

        return $url === '' ? null : new ConnectionTarget($url, $name, $port, $addresses);
    }

    /**
     * Whether the scheme is in the list (default: the policy's allowed schemes). Case-insensitive.
     *
     * @param list<string>|null $schemes
     */
    public function isAllowedScheme(string|Stringable|URLComponents $url, ?array $schemes = null): bool
    {
        $scheme = $this->tryParse($url)?->scheme();
        $allowed = $schemes === null ? $this->policy->allowedSchemes : array_map(strtolower(...), $schemes);

        return $scheme !== null && in_array(strtolower($scheme), $allowed, true);
    }

    /**
     * Whether the URL's host (or a bare host) matches one of the patterns
     * ("example.com", "*.example.com", IP, CIDR). An empty list allows nothing.
     *
     * @param list<string> $patterns
     *
     * @throws URLException for invalid patterns
     */
    public function isAllowedHost(string|Stringable|URLComponents $urlOrHost, array $patterns): bool
    {
        $host = $this->hostOf($urlOrHost);

        return $host !== null && $this->matchesPatterns($host, SecurityPolicy::normalizeHostPatterns($patterns));
    }

    /**
     * Same matching as isAllowedHost(); provided for readability in blocklist checks.
     *
     * @param list<string> $patterns
     *
     * @throws URLException for invalid patterns
     */
    public function isBlockedHost(string|Stringable|URLComponents $urlOrHost, array $patterns): bool
    {
        return $this->isAllowedHost($urlOrHost, $patterns);
    }

    /**
     * Whether the host is not on the public internet: any non-public IP (including numeric,
     * IPv4-mapped and NAT64 forms), "localhost", single-label names (resolved via search domains)
     * and NON_PUBLIC_SUFFIXES. This is a syntactic check: a public name can still resolve to a
     * private address, which only checkResolved() detects.
     */
    public function isPrivateHost(string|Stringable|URLComponents $urlOrHost): bool
    {
        $host = $this->hostOf($urlOrHost);

        return $host !== null && $this->isNonPublicHost($host);
    }

    /**
     * A valid host that isPrivateHost() does not flag (syntactic; see isPrivateHost()).
     */
    public function isPublicHost(string|Stringable|URLComponents $urlOrHost): bool
    {
        $host = $this->hostOf($urlOrHost);

        return $host !== null && !$this->isNonPublicHost($host);
    }

    /**
     * Whether the value is an IP address in standard notation (dotted-quad IPv4 or IPv6, brackets
     * optional) that is globally routable, or any valid IP when $allowPrivate is true.
     * Non-standard notations ("2130706433", "0x7f.1") are rejected.
     */
    public function validateIPAddress(string $ip, bool $allowPrivate = false): bool
    {
        $bare = strlen($ip) > 2 && $ip[0] === '[' && str_ends_with($ip, ']') ? substr($ip, 1, -1) : $ip;
        $flags = $bare === $ip ? 0 : FILTER_FLAG_IPV6;

        if (filter_var($bare, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }

        return $allowPrivate || IPAddress::isPublic($bare);
    }

    /**
     * Makes a user-supplied link safe for an href (policy default: SecurityPolicy::forLinks()):
     * surrounding whitespace and control characters are trimmed, tabs and newlines removed (as
     * browsers do, which is how "java\tscript:" attacks work), characters that must be encoded
     * are encoded, and credentials are stripped. The result must still pass the policy;
     * otherwise $fallback is returned.
     *
     * The result is a URL, not HTML: always escape it for the output context (htmlspecialchars()).
     */
    public function sanitizeURL(string $url, ?string $fallback = null, ?SecurityPolicy $policy = null): ?string
    {
        $policy ??= SecurityPolicy::forLinks();

        $clean = preg_replace('/^[\x00-\x20]+|[\x00-\x20]+$/', '', $url) ?? '';
        $clean = str_replace(["\t", "\n", "\r"], '', $clean);

        // Browsers treat "\" as "/" in web URLs, so a backslash in the authority would make a browser
        // and this parser disagree about the host ("https://trusted.com\@evil.com"). Refuse it.
        if (preg_match('~^(?:[A-Za-z][A-Za-z0-9+.\-]*:)?[/\\\\]{2}[^/?#]*\\\\~', $clean) === 1) {
            return $fallback;
        }

        // An HTML entity before the first ":" ("jav&#x09;ascript:") becomes a scheme once the
        // output is decoded by an HTML parser that the caller forgot to escape for.
        $colon = strpos($clean, ':');
        if ($colon !== false && preg_match('~^[^/?#]*&~', substr($clean, 0, $colon)) === 1) {
            return $fallback;
        }
        $clean = preg_replace_callback(
            '/[\x00-\x20\x7F"<>\\\\^`{|}]/',
            static fn (array $m): string => rawurlencode($m[0]),
            $clean,
        ) ?? '';

        try {
            $components = URLComponents::fromString($clean)->withoutCredentials();
        } catch (InvalidURLException) {
            return $fallback;
        }

        return $this->isSafeURL($components, $policy) ? $components->toString() : $fallback;
    }

    /**
     * Open-redirect protection: true for host-less references ("/account", "?tab=2", "#top")
     * and for http(s) URLs whose host is the base URL's host or matches $allowedHosts.
     * Rejects "//evil.com", "///evil.com", "https://trusted.com@evil.com", "javascript:", encoded
     * CR/LF and anything malformed (including backslash tricks such as "/\evil.com").
     *
     * @param list<string> $allowedHosts Host patterns, in addition to the base URL's host
     *
     * @throws URLException for invalid host patterns
     */
    public function isSafeRedirect(
        string|Stringable|URLComponents $target,
        string|Stringable|URLComponents|null $base = null,
        array $allowedHosts = [],
    ): bool {
        $baseHost = $base === null ? null : $this->tryParse($base)?->host();
        if ($baseHost !== null && $baseHost !== '') {
            $allowedHosts[] = $baseHost;
        }

        return $this->check($target, SecurityPolicy::forRedirects($allowedHosts))->isSafe();
    }

    /**
     * The target if isSafeRedirect() accepts it, otherwise $fallback.
     *
     * @param list<string> $allowedHosts
     */
    public function safeRedirect(
        string|Stringable|URLComponents $target,
        string $fallback = '/',
        string|Stringable|URLComponents|null $base = null,
        array $allowedHosts = [],
    ): string {
        if (!$this->isSafeRedirect($target, $base, $allowedHosts)) {
            return $fallback;
        }

        return $target instanceof URLComponents ? $target->toString() : (string) $target;
    }

    /**
     * @return list<Violation>
     */
    private function hostViolations(string $host, SecurityPolicy $policy): array
    {
        $domain = Domain::tryFrom($host);
        if ($domain === null) {
            return [Violation::InvalidHost];
        }

        // A Unicode host can only be judged after UTS #46 mapping (which turns "１２７.０.０.１" into
        // 127.0.0.1). Without ext-intl that mapping is unknown, so fail closed.
        if (preg_match('/[\x80-\xFF]/', $host) === 1 && IPAddress::uts46($host) === null) {
            return [Violation::InvalidHost];
        }

        $violations = [];

        if ($domain->isNumeric() && !$policy->allowAmbiguousHosts) {
            $violations[] = Violation::AmbiguousHost;
        }

        if (IPAddress::normalize($host) !== null && !$policy->allowIPAddresses) {
            $violations[] = Violation::IPAddressNotAllowed;
        }

        if (
            !$policy->allowUnicodeHosts
            && (preg_match('/[\x80-\xFF]/', $host) === 1 || stripos($host, 'xn--') !== false)
        ) {
            $violations[] = Violation::UnicodeHost;
        }

        if (!$policy->allowPrivateNetworks && $this->isNonPublicHost($host)) {
            $violations[] = Violation::PrivateNetwork;
        }

        if ($this->matchesPatterns($host, $policy->blockedHosts)) {
            $violations[] = Violation::HostBlocked;
        }

        if ($policy->allowedHosts !== null && !$this->matchesPatterns($host, $policy->allowedHosts)) {
            $violations[] = Violation::HostNotAllowed;
        }

        return $violations;
    }

    private function isNonPublicHost(string $host): bool
    {
        $ip = IPAddress::normalize($host);
        if ($ip !== null) {
            return !IPAddress::isPublic($ip);
        }

        $name = $this->asciiHost($host);
        if ($name === null) {
            return false;
        }

        $name = strtolower(rtrim($name, '.'));
        if (!str_contains($name, '.')) {
            return true;
        }

        foreach (self::NON_PUBLIC_SUFFIXES as $suffix) {
            if ($name === $suffix || str_ends_with($name, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $patterns Normalized patterns (see SecurityPolicy)
     */
    private function matchesPatterns(string $host, array $patterns): bool
    {
        if ($patterns === []) {
            return false;
        }

        $ip = IPAddress::normalize($host);
        $name = $ip === null ? $this->asciiHost($host) : null;
        $name = $name === null ? null : strtolower(rtrim($name, '.'));

        foreach ($patterns as $pattern) {
            if (str_contains($pattern, '/')) {
                if ($ip !== null && IPAddress::inCidr($ip, $pattern)) {
                    return true;
                }
            } elseif (str_starts_with($pattern, '*.')) {
                if ($name !== null && str_ends_with($name, substr($pattern, 1))) {
                    return true;
                }
            } elseif ($ip !== null ? ($ip === $pattern || IPAddress::inCidr($ip, $pattern)) : $name === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        $ascii = $this->asciiHost($host);

        return $ascii === null ? [] : $this->dns->resolve(strtolower(rtrim($ascii, '.')));
    }

    private function asciiHost(string $host): ?string
    {
        try {
            return Domain::fromString($host)->toAscii();
        } catch (URLException) {
            return null;
        }
    }

    private function hostOf(string|Stringable|URLComponents $urlOrHost): ?string
    {
        $domain = $this->domains->domainOf($urlOrHost);

        return $domain?->value();
    }

    private function tryParse(string|Stringable|URLComponents $url): ?URLComponents
    {
        try {
            return URLComponents::from($url);
        } catch (InvalidURLException) {
            return null;
        }
    }
}
