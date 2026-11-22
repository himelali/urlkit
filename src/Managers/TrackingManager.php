<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * SEO and campaign tracking.
 *
 * Tracking parameters are those recognized by the Normalizer (configurable, utm_* and the common
 * click identifiers by default), so this class and canonicalize() always agree.
 *
 * Localized URLs (alternateUrl(), hreflang()) support three strategies:
 *  - "path":      "/about" becomes "/bn/about"; a first segment that is one of $locales is replaced;
 *  - "query":     sets ?lang=bn (parameter name configurable);
 *  - "subdomain": "example.com" becomes "bn.example.com"; a first label that is "www" or one of
 *                 $locales is replaced.
 */
final class TrackingManager
{
    private const UTM_FIELDS = ['source', 'medium', 'campaign', 'term', 'content', 'id'];

    public function __construct(
        private readonly Normalizer $normalizer = new Normalizer(),
        private readonly Builder $builder = new Builder(),
    ) {
    }

    /**
     * Sets utm_* parameters; null arguments are skipped.
     *
     * @throws URLException when every argument is null
     */
    public function addUTM(
        string|Stringable|URLComponents $url,
        ?string $source = null,
        ?string $medium = null,
        ?string $campaign = null,
        ?string $term = null,
        ?string $content = null,
        ?string $id = null,
    ): URLComponents {
        $values = array_combine(self::UTM_FIELDS, [$source, $medium, $campaign, $term, $content, $id]);
        $parameters = [];
        foreach ($values as $field => $value) {
            if ($value !== null) {
                $parameters['utm_' . $field] = $value;
            }
        }

        if ($parameters === []) {
            throw URLException::invalidArgument('addUTM() needs at least one UTM value.');
        }

        $components = URLComponents::from($url);

        return $components->withQuery($components->toQuery()->set($parameters));
    }

    /**
     * utm_* parameters without the prefix: ['source' => 'newsletter', 'medium' => 'email'].
     *
     * @return array<string, mixed>
     */
    public function getUTM(string|Stringable|URLComponents $url): array
    {
        $utm = [];
        foreach (URLComponents::from($url)->toQuery()->toArray() as $key => $value) {
            if (stripos((string) $key, 'utm_') === 0) {
                $utm[strtolower(substr((string) $key, 4))] = $value;
            }
        }

        return $utm;
    }

    public function removeUTM(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->normalizer->removeTrackingParameters($url, ['utm_*']);
    }

    /**
     * Removes every configured tracking parameter (utm_*, gclid, fbclid, ...).
     *
     * @param list<string>|null $parameters
     */
    public function stripTracking(string|Stringable|URLComponents $url, ?array $parameters = null): URLComponents
    {
        return $this->normalizer->removeTrackingParameters($url, $parameters);
    }

    /**
     * Sets arbitrary tracking parameters (e.g. ['ref' => 'partner']).
     *
     * @param array<string, mixed> $parameters
     */
    public function addTracking(string|Stringable|URLComponents $url, array $parameters): URLComponents
    {
        $components = URLComponents::from($url);

        return $components->withQuery($components->toQuery()->set($parameters));
    }

    /**
     * The tracking parameters present in the URL.
     *
     * @return array<string, mixed>
     */
    public function getTracking(string|Stringable|URLComponents $url): array
    {
        $tracking = [];
        foreach (URLComponents::from($url)->toQuery()->toArray() as $key => $value) {
            if ($this->normalizer->isTrackingParameter((string) $key)) {
                $tracking[(string) $key] = $value;
            }
        }

        return $tracking;
    }

    /**
     * The canonical URL for <link rel="canonical">: absolute (relative URLs are resolved against
     * $base) and canonicalized (no tracking parameters, fragment or default port).
     *
     * @throws URLException when the URL is relative and no base is given
     */
    public function canonicalUrl(
        string|Stringable|URLComponents $url,
        string|Stringable|URLComponents|null $base = null,
        bool $sortQuery = false,
    ): URLComponents {
        $components = URLComponents::from($url);

        if ($components->isRelative()) {
            if ($base === null) {
                throw new URLException('A canonical URL must be absolute; pass a base URL for relative input.');
            }
            $components = $this->builder->resolve($base, $components);
        }

        return $this->normalizer->canonicalize($components, $sortQuery);
    }

    /**
     * The URL for og:url: the canonical URL, which must use http or https.
     *
     * @throws URLException for non-web URLs
     */
    public function openGraphUrl(
        string|Stringable|URLComponents $url,
        string|Stringable|URLComponents|null $base = null,
    ): URLComponents {
        $canonical = $this->canonicalUrl($url, $base);

        if (!in_array($canonical->scheme(), ['http', 'https'], true)) {
            throw new URLException('og:url must be an http(s) URL.');
        }

        return $canonical;
    }

    /**
     * The URL for another locale.
     *
     * @param list<string> $locales Known locales, used to replace an existing locale prefix/subdomain
     *
     * @throws URLException for invalid locales or strategies
     */
    public function alternateUrl(
        string|Stringable|URLComponents $url,
        string $locale,
        string $strategy = 'path',
        array $locales = [],
        string $parameter = 'lang',
    ): URLComponents {
        self::assertLocale($locale);
        $components = URLComponents::from($url);
        $known = array_map(strtolower(...), $locales);

        switch ($strategy) {
            case 'query':
                return $components->withQuery($components->toQuery()->set($parameter, $locale));

            case 'path':
                $segments = explode('/', ltrim($components->path(), '/'));
                if ($segments[0] !== '' && in_array(strtolower(rawurldecode($segments[0])), $known, true)) {
                    array_shift($segments);
                }
                $rest = implode('/', $segments);

                $suffix = $rest === '' ? ($components->path() === '' ? '' : '/') : '/' . $rest;

                return $components->withPath('/' . rawurlencode($locale) . $suffix);

            case 'subdomain':
                $host = $components->host();
                if ($host === null || $host === '') {
                    throw new URLException('The subdomain strategy needs a URL with a host.');
                }
                $labels = explode('.', $host);
                if (count($labels) > 2 && in_array(strtolower($labels[0]), [...$known, 'www'], true)) {
                    array_shift($labels);
                }

                return $components->withHost(strtolower($locale) . '.' . implode('.', $labels));

            default:
                throw URLException::invalidArgument(
                    sprintf('Unknown locale strategy "%s"; use "path", "query" or "subdomain".', $strategy),
                );
        }
    }

    /**
     * hreflang alternates: locale (hreflang code, "_" becomes "-") => URL, plus "x-default".
     * "x-default" is the URL for $default when given, otherwise the input URL.
     *
     * @param list<string> $locales
     *
     * @return array<string, string>
     */
    public function hreflang(
        string|Stringable|URLComponents $url,
        array $locales,
        string $strategy = 'path',
        ?string $default = null,
        string $parameter = 'lang',
    ): array {
        $components = URLComponents::from($url);
        $alternates = [];

        foreach ($locales as $locale) {
            $alternates[str_replace('_', '-', $locale)] = $this->alternateUrl(
                $components,
                $locale,
                $strategy,
                $locales,
                $parameter,
            )->toString();
        }

        $alternates['x-default'] = $default === null
            ? $components->toString()
            : $this->alternateUrl($components, $default, $strategy, $locales, $parameter)->toString();

        return $alternates;
    }

    private static function assertLocale(string $locale): void
    {
        if (preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/D', $locale) !== 1) {
            throw URLException::invalidArgument(
                sprintf('Invalid locale "%s" (expected e.g. "en", "pt-BR", "zh_Hant").', $locale),
            );
        }
    }
}
