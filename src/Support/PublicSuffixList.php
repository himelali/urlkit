<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

use Himelali\URLKit\Exceptions\URLException;

/**
 * Public Suffix List (https://publicsuffix.org/) lookups: public suffix, registrable domain, subdomain.
 *
 * A snapshot of the list ships with the package in two forms:
 *  - resources/public_suffix_list.dat: the unmodified upstream file (MPL-2.0);
 *  - resources/public_suffix_list.php: the same rules compiled to an ASCII (punycode) PHP array,
 *    which needs neither ext-intl nor parsing at runtime and is cached by OPcache.
 * Refresh both with `composer psl:update`. A custom list (.dat or compiled .php) can be passed to the constructor.
 *
 * Hosts must be passed in ASCII form (see Domain::normalized()). Rules from the PRIVATE section
 * (e.g. "github.io") are included by default, which matches browser behavior for cookies and site isolation.
 *
 * The list is loaded lazily on the first lookup and kept for the lifetime of this instance.
 */
final class PublicSuffixList
{
    public const ICANN = 0;
    public const PRIVATE = 1;

    /**
     * @var array<string, self::ICANN|self::PRIVATE>|null
     */
    private ?array $rules = null;

    public function __construct(private readonly ?string $path = null)
    {
    }

    public static function bundledPath(): string
    {
        return dirname(__DIR__, 2) . '/resources/public_suffix_list.php';
    }

    /**
     * Parses the upstream .dat format into rule => section. Unicode rules are converted to punycode
     * when ext-intl is available; otherwise they are skipped (they could not match ASCII hosts anyway).
     *
     * @return array<string, self::ICANN|self::PRIVATE>
     */
    public static function parse(string $contents): array
    {
        $rules = [];
        $section = self::ICANN;

        // Split on "\n" only: PCRE "\R" without the "u" modifier also treats byte 0x85 (NEL) as a
        // line break, and that byte occurs inside UTF-8 characters such as "公" (E5 85 AC).
        foreach (explode("\n", $contents) as $line) {
            $line = trim($line, " \t\r");

            if (str_contains($line, '===BEGIN PRIVATE DOMAINS===')) {
                $section = self::PRIVATE;
            } elseif (str_contains($line, '===BEGIN ICANN DOMAINS===')) {
                $section = self::ICANN;
            }

            if ($line === '' || str_starts_with($line, '//')) {
                continue;
            }

            // The rule ends at the first ASCII space or tab. Do not use PCRE "\s" here: without the
            // "u" modifier it also matches bytes 0x85 and 0xA0, which occur inside UTF-8 characters.
            $rule = self::toAsciiRule(strtolower(substr($line, 0, strcspn($line, " \t"))));
            if ($rule !== null) {
                $rules[$rule] = $section;
            }
        }

        return $rules;
    }

    /**
     * The public suffix of an ASCII hostname ("co.uk" for "shop.example.co.uk").
     * Unlisted TLDs fall back to the last label ("*" rule).
     */
    public function publicSuffix(string $host, bool $includePrivate = true): ?string
    {
        $labels = self::labels($host);
        if ($labels === null) {
            return null;
        }

        $rules = $this->rules();
        $count = count($labels);

        for ($i = 0; $i < $count; $i++) {
            $candidate = implode('.', array_slice($labels, $i));

            if (self::applies($rules, '!' . $candidate, $includePrivate)) {
                return implode('.', array_slice($labels, $i + 1));
            }

            if (self::applies($rules, $candidate, $includePrivate)) {
                return $candidate;
            }

            if (
                $i + 1 < $count
                && self::applies($rules, '*.' . implode('.', array_slice($labels, $i + 1)), $includePrivate)
            ) {
                return $candidate;
            }
        }

        return $labels[$count - 1];
    }

    /**
     * The registrable domain: public suffix plus one label ("example.co.uk").
     * Null when the host is itself a public suffix ("co.uk", "github.io") or not a hostname.
     */
    public function registrableDomain(string $host, bool $includePrivate = true): ?string
    {
        $labels = self::labels($host);
        $suffix = $this->publicSuffix($host, $includePrivate);

        if ($labels === null || $suffix === null) {
            return null;
        }

        $suffixLabels = substr_count($suffix, '.') + 1;
        if (count($labels) <= $suffixLabels) {
            return null;
        }

        return implode('.', array_slice($labels, -($suffixLabels + 1)));
    }

    /**
     * Labels to the left of the registrable domain ("shop.eu" for "shop.eu.example.co.uk"), or null.
     */
    public function subdomain(string $host, bool $includePrivate = true): ?string
    {
        $labels = self::labels($host);
        $registrable = $this->registrableDomain($host, $includePrivate);

        if ($labels === null || $registrable === null) {
            return null;
        }

        $sub = array_slice($labels, 0, count($labels) - substr_count($registrable, '.') - 1);

        return $sub === [] ? null : implode('.', $sub);
    }

    public function isPublicSuffix(string $host, bool $includePrivate = true): bool
    {
        $labels = self::labels($host);

        return $labels !== null && $this->publicSuffix($host, $includePrivate) === implode('.', $labels);
    }

    /**
     * @return array<string, self::ICANN|self::PRIVATE>
     */
    private function rules(): array
    {
        return $this->rules ??= $this->load($this->path ?? self::bundledPath());
    }

    /**
     * @return array<string, self::ICANN|self::PRIVATE>
     */
    private function load(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new URLException(
                sprintf('The Public Suffix List file "%s" does not exist or is not readable.', $path),
            );
        }

        if (str_ends_with($path, '.php')) {
            $rules = require $path;
            if (!is_array($rules)) {
                throw new URLException(sprintf('The compiled Public Suffix List "%s" must return an array.', $path));
            }

            $valid = [];
            foreach ($rules as $rule => $section) {
                if (is_string($rule) && ($section === self::ICANN || $section === self::PRIVATE)) {
                    $valid[$rule] = $section;
                }
            }

            return $valid;
        }

        return self::parse((string) file_get_contents($path));
    }

    /**
     * @param array<string, self::ICANN|self::PRIVATE> $rules
     */
    private static function applies(array $rules, string $rule, bool $includePrivate): bool
    {
        return isset($rules[$rule]) && ($includePrivate || $rules[$rule] === self::ICANN);
    }

    /**
     * @return non-empty-list<string>|null
     */
    private static function labels(string $host): ?array
    {
        $host = strtolower(str_ends_with($host, '.') ? substr($host, 0, -1) : $host);

        if ($host === '' || IPAddress::isIP($host) || preg_match('/^[\x21-\x7E]+$/D', $host) !== 1) {
            return null;
        }

        $labels = explode('.', $host);

        return in_array('', $labels, true) ? null : $labels;
    }

    private static function toAsciiRule(string $rule): ?string
    {
        if (preg_match('/^[\x21-\x7E]+$/D', $rule) === 1) {
            return $rule;
        }

        if (!function_exists('idn_to_ascii')) {
            return null;
        }

        $prefix = '';
        if (str_starts_with($rule, '!')) {
            $prefix = '!';
        } elseif (str_starts_with($rule, '*.')) {
            $prefix = '*.';
        }

        $ascii = idn_to_ascii(substr($rule, strlen($prefix)), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false ? null : $prefix . strtolower($ascii);
    }
}
