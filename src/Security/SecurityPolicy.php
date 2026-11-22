<?php

declare(strict_types=1);

namespace Himelali\URLKit\Security;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Support\OptionReader;
use Himelali\URLKit\ValueObjects\Domain;

/**
 * Immutable security policy. The defaults are deliberately strict (default-deny):
 *
 *  - only http and https;
 *  - absolute URLs only;
 *  - no credentials ("https://trusted.com@evil.com" style phishing);
 *  - no private, loopback, link-local, unspecified, reserved or multicast addresses, and no
 *    "localhost", single-label or special-use names (.local, .internal, .home.arpa, ...);
 *  - no ambiguous numeric hosts ("2130706433", "0x7f.1"), which parsers interpret differently;
 *  - no percent-encoded control characters ("%0D%0A" header injection);
 *  - at most 8192 bytes.
 *
 * Host patterns (allowedHosts, blockedHosts):
 *  - "example.com"    exactly that host;
 *  - "*.example.com"  any subdomain of example.com (not example.com itself; list both if needed);
 *  - "192.0.2.10", "::1"  an IP address; "10.0.0.0/8", "fc00::/7"  a CIDR block.
 * Patterns are normalized (lowercase, punycode, no trailing dot) when the policy is created;
 * invalid patterns throw immediately.
 *
 * allowedHosts = null means "any host" (subject to the other rules); [] means "no host".
 */
final readonly class SecurityPolicy
{
    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<int>|null */
    public ?array $allowedPorts;

    /** @var list<string>|null */
    public ?array $allowedHosts;

    /** @var list<string> */
    public array $blockedHosts;

    /**
     * @param list<string>      $allowedSchemes
     * @param list<int>|null    $allowedPorts   Effective ports; null allows any port
     * @param list<string>|null $allowedHosts   Host patterns; null allows any host
     * @param list<string>      $blockedHosts   Host patterns, checked before the allowlist
     *
     * @throws URLException for invalid schemes, ports or host patterns
     */
    public function __construct(
        array $allowedSchemes = ['http', 'https'],
        public bool $allowRelative = false,
        public bool $allowCredentials = false,
        public bool $allowPrivateNetworks = false,
        public bool $allowIPAddresses = true,
        public bool $allowAmbiguousHosts = false,
        public bool $allowUnicodeHosts = true,
        ?array $allowedPorts = null,
        ?array $allowedHosts = null,
        array $blockedHosts = [],
        public int $maxLength = 8192,
        public bool $rejectEncodedControlCharacters = true,
    ) {
        $this->allowedSchemes = self::normalizeSchemes($allowedSchemes);
        $this->allowedPorts = $allowedPorts === null ? null : self::validatePorts($allowedPorts);
        $this->allowedHosts = $allowedHosts === null ? null : self::normalizeHostPatterns($allowedHosts);
        $this->blockedHosts = self::normalizeHostPatterns($blockedHosts);

        if ($maxLength < 1) {
            throw URLException::invalidArgument('The maximum URL length must be at least 1.');
        }
    }

    /**
     * Builds a policy from a config array with snake_case keys. Missing keys use the strict defaults.
     * Keys: allowed_schemes, allow_relative, allow_credentials, allow_private_networks,
     * allow_ip_addresses, allow_ambiguous_hosts, allow_unicode_hosts, allowed_ports, allowed_hosts
     * (null or missing: any host; []: none), blocked_hosts, max_length, reject_encoded_control_characters.
     *
     * @param array<array-key, mixed> $options
     *
     * @throws URLException for unknown keys, wrong types or invalid values
     */
    public static function fromArray(array $options): self
    {
        $read = new OptionReader($options, 'urlkit.security', [
            'allowed_schemes', 'allow_relative', 'allow_credentials', 'allow_private_networks', 'allow_ip_addresses',
            'allow_ambiguous_hosts', 'allow_unicode_hosts', 'allowed_ports', 'allowed_hosts', 'blocked_hosts',
            'max_length', 'reject_encoded_control_characters',
        ]);
        $defaults = new self();

        return new self(
            allowedSchemes: $read->stringList('allowed_schemes') ?? $defaults->allowedSchemes,
            allowRelative: $read->bool('allow_relative') ?? $defaults->allowRelative,
            allowCredentials: $read->bool('allow_credentials') ?? $defaults->allowCredentials,
            allowPrivateNetworks: $read->bool('allow_private_networks') ?? $defaults->allowPrivateNetworks,
            allowIPAddresses: $read->bool('allow_ip_addresses') ?? $defaults->allowIPAddresses,
            allowAmbiguousHosts: $read->bool('allow_ambiguous_hosts') ?? $defaults->allowAmbiguousHosts,
            allowUnicodeHosts: $read->bool('allow_unicode_hosts') ?? $defaults->allowUnicodeHosts,
            allowedPorts: $read->intList('allowed_ports'),
            allowedHosts: $read->stringList('allowed_hosts'),
            blockedHosts: $read->stringList('blocked_hosts') ?? [],
            maxLength: $read->int('max_length') ?? $defaults->maxLength,
            rejectEncodedControlCharacters: $read->bool(
                'reject_encoded_control_characters',
            ) ?? $defaults->rejectEncodedControlCharacters,
        );
    }

    /**
     * For URLs the server will fetch (webhooks, image proxies, link previews): the default rules
     * plus ports 80 and 443 only. Combine with SecurityManager::checkResolved() to verify DNS.
     */
    public static function forOutboundRequests(): self
    {
        return new self(allowedPorts: [80, 443]);
    }

    /**
     * For user-supplied links rendered in HTML (href): http, https, mailto and tel; relative
     * links allowed; private hosts allowed (they are only reached by the visitor's browser);
     * credentials still rejected.
     */
    public static function forLinks(): self
    {
        return new self(
            allowedSchemes: ['http', 'https', 'mailto', 'tel'],
            allowRelative: true,
            allowPrivateNetworks: true,
        );
    }

    /**
     * For redirect targets taken from user input (?next=...): relative references and http(s)
     * URLs to the listed hosts only.
     *
     * @param list<string> $allowedHosts
     */
    public static function forRedirects(array $allowedHosts = []): self
    {
        return new self(allowRelative: true, allowPrivateNetworks: true, allowedHosts: $allowedHosts);
    }

    /**
     * @param list<string> $schemes
     */
    public function withAllowedSchemes(array $schemes): self
    {
        return $this->copy(allowedSchemes: $schemes);
    }

    /**
     * @param list<string>|null $patterns Null allows any host
     */
    public function withAllowedHosts(?array $patterns): self
    {
        return $this->copy(allowedHosts: $patterns);
    }

    /**
     * @param list<string> $patterns
     */
    public function withBlockedHosts(array $patterns): self
    {
        return $this->copy(blockedHosts: $patterns);
    }

    /**
     * @param list<int>|null $ports Null allows any port
     */
    public function withAllowedPorts(?array $ports): self
    {
        return $this->copy(allowedPorts: $ports);
    }

    public function withRelative(bool $allow = true): self
    {
        return $this->copy(allowRelative: $allow);
    }

    public function withCredentials(bool $allow = true): self
    {
        return $this->copy(allowCredentials: $allow);
    }

    public function withPrivateNetworks(bool $allow = true): self
    {
        return $this->copy(allowPrivateNetworks: $allow);
    }

    public function withIPAddresses(bool $allow = true): self
    {
        return $this->copy(allowIPAddresses: $allow);
    }

    public function withAmbiguousHosts(bool $allow = true): self
    {
        return $this->copy(allowAmbiguousHosts: $allow);
    }

    public function withUnicodeHosts(bool $allow = true): self
    {
        return $this->copy(allowUnicodeHosts: $allow);
    }

    public function withMaxLength(int $maxLength): self
    {
        return $this->copy(maxLength: $maxLength);
    }

    public function withEncodedControlCharacters(bool $allow = true): self
    {
        return $this->copy(rejectEncodedControlCharacters: !$allow);
    }

    /**
     * Null (or false for the two nullable lists) means "keep the current value".
     *
     * @param list<string>|null       $allowedSchemes
     * @param list<int>|false|null    $allowedPorts
     * @param list<string>|false|null $allowedHosts
     * @param list<string>|null       $blockedHosts
     */
    private function copy(
        ?array $allowedSchemes = null,
        ?bool $allowRelative = null,
        ?bool $allowCredentials = null,
        ?bool $allowPrivateNetworks = null,
        ?bool $allowIPAddresses = null,
        ?bool $allowAmbiguousHosts = null,
        ?bool $allowUnicodeHosts = null,
        array|false|null $allowedPorts = false,
        array|false|null $allowedHosts = false,
        ?array $blockedHosts = null,
        ?int $maxLength = null,
        ?bool $rejectEncodedControlCharacters = null,
    ): self {
        return new self(
            allowedSchemes: $allowedSchemes ?? $this->allowedSchemes,
            allowRelative: $allowRelative ?? $this->allowRelative,
            allowCredentials: $allowCredentials ?? $this->allowCredentials,
            allowPrivateNetworks: $allowPrivateNetworks ?? $this->allowPrivateNetworks,
            allowIPAddresses: $allowIPAddresses ?? $this->allowIPAddresses,
            allowAmbiguousHosts: $allowAmbiguousHosts ?? $this->allowAmbiguousHosts,
            allowUnicodeHosts: $allowUnicodeHosts ?? $this->allowUnicodeHosts,
            allowedPorts: $allowedPorts === false ? $this->allowedPorts : $allowedPorts,
            allowedHosts: $allowedHosts === false ? $this->allowedHosts : $allowedHosts,
            blockedHosts: $blockedHosts ?? $this->blockedHosts,
            maxLength: $maxLength ?? $this->maxLength,
            rejectEncodedControlCharacters: $rejectEncodedControlCharacters ?? $this->rejectEncodedControlCharacters,
        );
    }
    /**
     * @param list<string> $schemes
     *
     * @return list<string>
     */
    private static function normalizeSchemes(array $schemes): array
    {
        $normalized = [];
        foreach ($schemes as $scheme) {
            if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/D', $scheme) !== 1) {
                throw URLException::invalidArgument(sprintf('Invalid scheme "%s" in security policy.', $scheme));
            }
            $normalized[] = strtolower($scheme);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param list<int> $ports
     *
     * @return list<int>
     */
    private static function validatePorts(array $ports): array
    {
        foreach ($ports as $port) {
            if ($port < 0 || $port > 65535) {
                throw URLException::invalidArgument(sprintf('Invalid port %d in security policy.', $port));
            }
        }

        return array_values(array_unique($ports));
    }

    /**
     * Validates and normalizes host patterns (see the class documentation).
     *
     * @param list<string> $patterns
     *
     * @return list<string>
     *
     * @throws URLException for an invalid pattern
     */
    public static function normalizeHostPatterns(array $patterns): array
    {
        $normalized = [];
        foreach ($patterns as $pattern) {
            $normalized[] = self::normalizePattern($pattern);
        }

        return array_values(array_unique($normalized));
    }

    private static function normalizePattern(string $pattern): string
    {
        $invalid = static fn (): URLException => URLException::invalidArgument(sprintf(
            'Invalid host pattern "%s": use "example.com", "*.example.com", an IP address or a CIDR block.',
            $pattern,
        ));

        if (str_contains($pattern, '/')) {
            if (!IPAddress::isValidCidr($pattern)) {
                throw $invalid();
            }
            [$network, $bits] = explode('/', $pattern, 2);

            return IPAddress::normalize($network) . '/' . (int) $bits;
        }

        $wildcard = str_starts_with($pattern, '*.');
        $domain = Domain::tryFrom($wildcard ? substr($pattern, 2) : $pattern);

        if ($domain === null || $domain->isNumeric() || ($wildcard && !$domain->isHostname())) {
            throw $invalid();
        }

        if ($domain->isIP()) {
            return (string) IPAddress::normalize($domain->value());
        }

        return ($wildcard ? '*.' : '') . $domain->normalized();
    }
}
