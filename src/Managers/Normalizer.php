<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\IPAddress;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * URL normalization in two clearly separated tiers.
 *
 * normalize(): only transformations that RFC 3986 section 6 guarantees do not change which resource
 * the URL identifies:
 *  - lowercase scheme and host, compressed IPv6;
 *  - remove the default port;
 *  - percent-encoding: uppercase hex, decode unreserved characters, encode IRI (non-ASCII) characters;
 *  - remove "." and ".." segments (only for absolute paths, where it is safe);
 *  - an empty path becomes "/" for http, https, ws, wss and ftp.
 *
 * canonicalize(): normalize() plus opinionated steps commonly wanted for caching keys and SEO:
 *  - punycode (ASCII) host (needs ext-intl for Unicode hosts);
 *  - collapse duplicate slashes, drop an empty "?", remove tracking parameters, remove the fragment;
 *  - optionally sort query parameters.
 *
 * Neither tier ever sorts the query unless asked, removes "www." or changes trailing slashes.
 * Every method accepts a string or URLComponents and returns a new URLComponents.
 */
final class Normalizer
{
    /**
     * Tracking parameter names, case-insensitive. A trailing "*" matches a prefix.
     *
     * @var list<string>
     */
    public const DEFAULT_TRACKING_PARAMETERS = [
        'utm_*', 'mtm_*', 'pk_*',
        'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid', 'gad_source', 'srsltid',
        'fbclid', 'igshid', 'msclkid', 'twclid', 'ttclid', 'li_fat_id', 'epik', 'yclid', 'ysclid',
        'mc_cid', 'mc_eid', '_ga', '_gl', '_hsenc', '_hsmi', '__hssc', '__hstc', '__hsfp', 'hsctatracking',
        'mkt_tok', 'oly_anon_id', 'oly_enc_id', 'vero_id', 'vero_conv', 'rb_clickid', 's_cid', 'irclickid', 'wickedid',
    ];

    /**
     * @param list<string> $trackingParameters
     */
    public function __construct(
        private readonly Encoder $encoder = new Encoder(),
        private readonly array $trackingParameters = self::DEFAULT_TRACKING_PARAMETERS,
    ) {
    }

    /**
     * @throws InvalidURLException
     */
    public function normalize(string|Stringable|URLComponents $url): URLComponents
    {
        $url = $this->normalizeScheme($url);
        $url = $this->lowercaseHost($url);
        $url = $this->removeDefaultPort($url);
        $url = $this->normalizeEncoding($url);

        if (str_starts_with($url->path(), '/')) {
            $url = $this->removeDotSegments($url);
        }

        if ($url->path() === '' && $url->host() !== null && Syntax::requiresHost($url->scheme())) {
            $url = $url->withPath('/');
        }

        return $url;
    }

    /**
     * @throws InvalidURLException
     * @throws URLException when the host contains Unicode and ext-intl is not installed
     */
    public function canonicalize(string|Stringable|URLComponents $url, bool $sortQuery = false): URLComponents
    {
        // Collapse duplicate slashes before normalize() removes dot segments: the other order
        // can leave "/.//x" (the guard against an authority-like path), which is not stable.
        $url = $this->removeDuplicateSlashes($url);
        $url = $this->normalize($url);
        $url = $this->toAsciiHost($url);
        $url = $this->removeTrackingParameters($url);
        $url = $this->removeEmptyQuery($url);
        $url = $this->removeFragment($url);

        return $sortQuery ? $this->sortQuery($url) : $url;
    }

    /**
     * Whether normalize() would leave the URL unchanged. Invalid URLs are not normalized.
     */
    public function isNormalized(string|Stringable|URLComponents $url): bool
    {
        try {
            $components = URLComponents::from($url);

            return $this->normalize($components)->toString() === $components->toString();
        } catch (URLException) {
            return false;
        }
    }

    /**
     * Whether canonicalize() would leave the URL unchanged. Invalid URLs are not canonical.
     */
    public function isCanonical(string|Stringable|URLComponents $url, bool $sortQuery = false): bool
    {
        try {
            $components = URLComponents::from($url);

            return $this->canonicalize($components, $sortQuery)->toString() === $components->toString();
        } catch (URLException) {
            return false;
        }
    }

    public function normalizeScheme(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $scheme = $url->scheme();

        return $scheme === null ? $url : $url->withScheme(strtolower($scheme));
    }

    /**
     * Lowercases the host. IPv6 literals are compressed; Unicode hosts are lowercased via
     * ext-intl when available (otherwise only ASCII letters are lowercased).
     */
    public function lowercaseHost(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $host = $url->host();

        if ($host === null || $host === '') {
            return $url;
        }

        if ($host[0] === '[') {
            return $url->withHost('[' . IPAddress::normalize($host) . ']');
        }

        $lower = strtolower($this->encoder->normalizeEncoding($host));
        $lower = preg_replace_callback(
            '/%[0-9a-f]{2}/',
            static fn (array $m): string => strtoupper($m[0]),
            $lower,
        ) ?? $lower;

        if (preg_match('/[\x80-\xFF]/', $lower) === 1 && function_exists('idn_to_utf8')) {
            try {
                $lower = Domain::fromString((string) Domain::fromString($lower)->toAscii())->toUnicode();
            } catch (URLException) {
                // Not a valid IDN: keep the ASCII-lowercased form.
            }
        }

        return $url->withHost($lower);
    }

    /**
     * Converts a Unicode host to its punycode form ("bücher.de" becomes "xn--bcher-kva.de").
     *
     * @throws URLException when the host contains Unicode and ext-intl is not installed
     */
    public function toAsciiHost(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $host = $url->host();

        if ($host === null || preg_match('/[\x80-\xFF]/', $host) !== 1) {
            return $url;
        }

        // A reg-name that is not a DNS hostname (e.g. with sub-delims) has no punycode form: keep it.
        $domain = Domain::tryFrom($host);

        return $domain === null ? $url : $url->withHost($domain->toAscii());
    }

    public function removeDefaultPort(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->port() !== null && $url->port() === Syntax::defaultPort(
            $url->scheme(),
        ) ? $url->withoutPort() : $url;
    }

    /**
     * Collapses repeated slashes in the path ("/a//b" becomes "/a/b"). This can change the
     * resource on some servers, which is why normalize() does not do it.
     */
    public function removeDuplicateSlashes(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->withPath($url->toPath()->withoutDuplicateSlashes()->value());
    }

    /**
     * Removes "." and ".." segments (RFC 3986 section 5.2.4). Note that on a relative path such as
     * "../a" this changes its meaning; normalize() therefore only applies it to absolute paths.
     */
    public function removeDotSegments(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->withPath($url->toPath()->withoutDotSegments()->value());
    }

    /**
     * Encodes characters that are not allowed (e.g. Unicode in an IRI) and normalizes existing
     * escapes (uppercase hex, unreserved characters decoded) in userinfo, path, query and fragment.
     */
    public function normalizeEncoding(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $e = $this->encoder;

        $user = $url->username();
        $pass = $url->password();
        $query = $url->query();
        $fragment = $url->fragment();

        return new URLComponents(
            scheme: $url->scheme(),
            host: $url->host(),
            port: $url->port(),
            path: $e->normalizeEncoding($e->encodePath($url->path())),
            query: $query === null ? null : $e->normalizeEncoding($e->encodeQuery($query)),
            fragment: $fragment === null ? null : $e->normalizeEncoding($e->encodeFragment($fragment)),
            user: $user === null ? null : $e->normalizeEncoding($user),
            pass: $pass === null ? null : $e->normalizeEncoding($pass),
        );
    }

    /**
     * Removes a leading "www." label from a hostname. IP addresses are never changed.
     */
    public function removeWWW(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $host = $url->host();

        if ($host === null || strlen($host) <= 4 || strncasecmp($host, 'www.', 4) !== 0 || IPAddress::isIP($host)) {
            return $url;
        }

        return $url->withHost(substr($host, 4));
    }

    /**
     * Adds "www." to a multi-label hostname that does not have it. IP addresses, single-label hosts
     * ("localhost") and *.localhost are never changed.
     */
    public function addWWW(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);
        $host = $url->host();
        $domain = $host === null || $host === '' ? null : Domain::tryFrom($host);

        if (
            $host === null
            || $domain === null
            || !$domain->isHostname()
            || $domain->isNumeric()
            || $domain->isLocalhost()
            || !str_contains(rtrim($host, '.'), '.')
            || strncasecmp($host, 'www.', 4) === 0
        ) {
            return $url;
        }

        return $url->withHost('www.' . $host);
    }

    /**
     * Drops an empty query delimiter ("https://example.com/?" becomes "https://example.com/").
     * Parameters are not touched; see removeEmptyParameters().
     */
    public function removeEmptyQuery(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->query() === '' ? $url->withoutQuery() : $url;
    }

    /**
     * Removes parameters with an empty value ("a=" and bare "a"), and the "?" if nothing is left.
     */
    public function removeEmptyParameters(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->query() === null ? $url : $url->withQuery($url->toQuery()->withoutEmptyValues());
    }

    /**
     * Removes tracking parameters (utm_*, gclid, fbclid, ...). Pass a list to override the defaults.
     *
     * @param list<string>|null $parameters
     */
    public function removeTrackingParameters(
        string|Stringable|URLComponents $url,
        ?array $parameters = null,
    ): URLComponents {
        $url = URLComponents::from($url);
        if ($url->query() === null) {
            return $url;
        }

        $query = $url->toQuery();
        $tracking = array_values(array_filter(
            $query->keys(),
            fn (string $key): bool => $this->isTrackingParameter($key, $parameters),
        ));

        return $tracking === [] ? $url : $url->withQuery($query->remove($tracking));
    }

    /**
     * @param list<string>|null $parameters Defaults to the configured tracking parameters
     */
    public function isTrackingParameter(string $name, ?array $parameters = null): bool
    {
        $name = strtolower($name);

        foreach ($parameters ?? $this->trackingParameters as $pattern) {
            $pattern = strtolower($pattern);
            $matches = str_ends_with($pattern, '*')
                ? str_starts_with($name, substr($pattern, 0, -1))
                : $name === $pattern;

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function trackingParameters(): array
    {
        return $this->trackingParameters;
    }

    /**
     * Stable sort of query parameters by name (only when explicitly requested).
     */
    public function sortQuery(string|Stringable|URLComponents $url): URLComponents
    {
        $url = URLComponents::from($url);

        return $url->query() === null ? $url : $url->withQuery($url->toQuery()->sort());
    }

    public function removeFragment(string|Stringable|URLComponents $url): URLComponents
    {
        return URLComponents::from($url)->withoutFragment();
    }
}
