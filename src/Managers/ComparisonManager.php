<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * URL comparison.
 *
 *  - equals():      exact equality of the URLs as written (no normalization);
 *  - equivalent():  equality after normalize() (RFC 3986 section 6), optionally ignoring query order
 *                   and/or the fragment;
 *  - contains(), startsWith(), endsWith(): plain string tests on the URL as written. They are NOT
 *    security checks: "https://example.com.evil.com" starts with "https://example.com". Use
 *    compareOrigin() or matches() for trust decisions;
 *  - matches():     wildcard patterns where "*" matches within one host label sequence or path
 *                   segment (never "/", "?", "#" or "@") and "**" matches anything;
 *  - comparePath(), compareQuery(), compareOrigin(): component-level equivalence;
 *  - diff():        component-by-component differences.
 *
 * Predicates return false for unparseable input; diff() throws.
 */
final class ComparisonManager
{
    private const MASK = '********';

    public function __construct(private readonly Normalizer $normalizer = new Normalizer())
    {
    }

    public function equals(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        $first = $this->tryParse($a);
        $second = $this->tryParse($b);

        return $first !== null && $second !== null && $first->equals($second);
    }

    public function equivalent(
        string|Stringable|URLComponents $a,
        string|Stringable|URLComponents $b,
        bool $ignoreQueryOrder = false,
        bool $ignoreFragment = false,
    ): bool {
        $first = $this->comparable($a, $ignoreQueryOrder, $ignoreFragment);

        return $first !== null && $first === $this->comparable($b, $ignoreQueryOrder, $ignoreFragment);
    }

    public function contains(string|Stringable|URLComponents $url, string $needle): bool
    {
        $string = $this->tryParse($url)?->toString();

        return $string !== null && str_contains($string, $needle);
    }

    public function startsWith(string|Stringable|URLComponents $url, string $prefix): bool
    {
        $string = $this->tryParse($url)?->toString();

        return $string !== null && str_starts_with($string, $prefix);
    }

    public function endsWith(string|Stringable|URLComponents $url, string $suffix): bool
    {
        $string = $this->tryParse($url)?->toString();

        return $string !== null && str_ends_with($string, $suffix);
    }

    /**
     * Whether the URL (as written, case-sensitive) matches any of the wildcard patterns.
     * "*" matches any run of characters except "/", "?", "#" and "@"; "**" matches anything.
     *
     * "https://*.example.com/**" matches "https://api.example.com/v1/users" but not
     * "https://evil.com/?.example.com/" or "https://a.example.com@evil.com/".
     * Normalize the URL first to match case-insensitively on scheme and host.
     *
     * @param string|list<string> $patterns
     */
    public function matches(string|Stringable|URLComponents $url, string|array $patterns): bool
    {
        $string = $this->tryParse($url)?->toString();
        if ($string === null) {
            return false;
        }

        foreach ((array) $patterns as $pattern) {
            if (preg_match(self::patternToRegex($pattern), $string) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Equal paths after normalization (dot segments, percent-encoding, "/" for an empty web path).
     */
    public function comparePath(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        $first = $this->normalized($a);
        $second = $this->normalized($b);

        return $first !== null && $second !== null && $first->path() === $second->path();
    }

    /**
     * Equal decoded query parameters. Order matters unless $ignoreOrder is true; repeated keys count.
     * "?" (empty query) and no query are equal.
     */
    public function compareQuery(
        string|Stringable|URLComponents $a,
        string|Stringable|URLComponents $b,
        bool $ignoreOrder = false,
    ): bool {
        $first = $this->tryParse($a)?->toQuery()->pairs();
        $second = $this->tryParse($b)?->toQuery()->pairs();

        if ($first === null || $second === null) {
            return false;
        }

        if ($ignoreOrder) {
            $first = self::sortedPairs($first);
            $second = self::sortedPairs($second);
        }

        return $first === $second;
    }

    /**
     * Same scheme, host and effective port.
     */
    public function compareOrigin(string|Stringable|URLComponents $a, string|Stringable|URLComponents $b): bool
    {
        try {
            $first = $this->tryParse($a)?->origin();
            $second = $this->tryParse($b)?->origin();
        } catch (URLException) {
            return false;
        }

        return $first !== null && $second !== null && $first->equals($second);
    }

    /**
     * Differences between two URLs, keyed by component. Each entry is ['from' => ..., 'to' => ...]
     * with raw component values; passwords are masked. When the query differs, a "parameters" entry
     * lists decoded parameters that were 'added', 'removed' or 'changed'. Identical URLs give [].
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws InvalidURLException
     */
    public function diff(string|Stringable|URLComponents $from, string|Stringable|URLComponents $to): array
    {
        $fromUrl = URLComponents::from($from);
        $toUrl = URLComponents::from($to);
        $a = $fromUrl->toArray();
        $b = $toUrl->toArray();

        $names = [
            'scheme' => 'scheme',
            'user' => 'username',
            'pass' => 'password',
            'host' => 'host',
            'port' => 'port',
            'path' => 'path',
            'query' => 'query',
            'fragment' => 'fragment',
        ];
        $diff = [];

        foreach ($names as $key => $name) {
            if ($a[$key] === $b[$key]) {
                continue;
            }

            $diff[$name] = $key === 'pass'
                ? ['from' => $a[$key] === null ? null : self::MASK, 'to' => $b[$key] === null ? null : self::MASK]
                : ['from' => $a[$key], 'to' => $b[$key]];
        }

        if (isset($diff['query'])) {
            $diff['parameters'] = self::parameterDiff($fromUrl->toQuery()->toArray(), $toUrl->toQuery()->toArray());
        }

        return $diff;
    }

    /**
     * @param array<array-key, mixed> $from
     * @param array<array-key, mixed> $to
     *
     * @return array{
     *     added: array<array-key, mixed>,
     *     removed: array<array-key, mixed>,
     *     changed: array<array-key, array{from: mixed, to: mixed}>
     * }
     */
    private static function parameterDiff(array $from, array $to): array
    {
        $changed = [];
        foreach (array_intersect_key($from, $to) as $key => $value) {
            if ($value !== $to[$key]) {
                $changed[$key] = ['from' => $value, 'to' => $to[$key]];
            }
        }

        return [
            'added' => array_diff_key($to, $from),
            'removed' => array_diff_key($from, $to),
            'changed' => $changed,
        ];
    }

    private static function patternToRegex(string $pattern): string
    {
        $parts = preg_split('/(\*\*|\*)/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        $regex = '';
        foreach ($parts as $part) {
            $regex .= match ($part) {
                '**' => '.*',
                '*' => '[^/?#@]*',
                default => preg_quote($part, '~'),
            };
        }

        return '~^' . $regex . '$~D';
    }

    private function comparable(
        string|Stringable|URLComponents $url,
        bool $ignoreQueryOrder,
        bool $ignoreFragment,
    ): ?string {
        $normalized = $this->normalized($url);
        if ($normalized === null) {
            return null;
        }

        if ($ignoreFragment) {
            $normalized = $normalized->withoutFragment();
        }

        if ($ignoreQueryOrder) {
            // Same ordering as compareQuery(ignoreOrder: true), so both "ignore order" APIs agree.
            $pairs = $normalized->query() === null ? null : self::sortedPairs($normalized->toQuery()->pairs());

            return $normalized->withoutQuery()->toString() . "\n" . json_encode($pairs);
        }

        return $normalized->toString();
    }

    /**
     * Sorts decoded pairs by key, then bare key before empty value, then value.
     *
     * @param list<array{0: string, 1: string|null}> $pairs
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private static function sortedPairs(array $pairs): array
    {
        usort(
            $pairs,
            static fn (array $x, array $y): int => [
                $x[0],
                $x[1] === null ? 0 : 1,
                $x[1] ?? '',
            ] <=> [$y[0], $y[1] === null ? 0 : 1, $y[1] ?? ''],
        );

        return $pairs;
    }

    private function normalized(string|Stringable|URLComponents $url): ?URLComponents
    {
        $components = $this->tryParse($url);

        try {
            return $components === null ? null : $this->normalizer->normalize($components);
        } catch (URLException) {
            return null;
        }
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
