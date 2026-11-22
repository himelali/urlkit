<?php

declare(strict_types=1);

namespace Himelali\URLKit;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLTemplate;
use Stringable;

/**
 * Himelali URLKit static API.
 *
 * Conventions
 *  - Methods that change a URL return the new URL as a string; the input is never modified.
 *  - Component getters return the component as written in the URL (still percent-encoded);
 *    segments(), filename(), getQuery() and similar return decoded values.
 *  - is*()/has*() predicates never throw: unparseable input simply returns false.
 *  - Other methods throw InvalidURLException for unparseable input.
 *  - Request-specific methods (current(), full(), previous(), root(), home(), and defaults of
 *    base(), origin(), to(), absolute(), relative(), isExternal(), isInternal()) use the configured
 *    URLResolverInterface. They return null when no request is available (e.g. in CLI), or throw
 *    URLException when a base URL is required and none is available.
 *
 * All logic lives in the services (see Services); UrlKitBuilder uses the very same instances.
 */
final class UrlKit
{
    /**
     * The library version (Semantic Versioning). Updated for every release; a test keeps it in
     * line with the release notes and the Composer branch alias.
     */
    public const VERSION = '1.0.0';

    private static ?Services $services = null;

    private function __construct()
    {
    }

    // ------------------------------------------------------------------
    // Version
    // ------------------------------------------------------------------

    /**
     * The library version, e.g. "1.0.0".
     */
    public static function version(): string
    {
        return self::VERSION;
    }

    /**
     * Compares the installed version with $version, like version_compare(PHP_VERSION, ...):
     * versionCompare('1.2') is true from 1.2.0 on; versionCompare('2.0', '<') is true before 2.0.
     * Missing parts count as zero ("1.2" means "1.2.0"), unlike version_compare(), which ranks
     * "1.2" below "1.2.0".
     *
     * @param string $version  "MAJOR[.MINOR[.PATCH]]" with an optional pre-release ("1.0.0-beta.1")
     * @param string $operator One of <, <=, >, >=, ==, !=
     *
     * @throws URLException for a malformed version or an unknown operator
     */
    public static function versionCompare(string $version, string $operator = '>='): bool
    {
        if (preg_match('/^(\d+(?:\.\d+){0,2})(-[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?$/D', $version, $m) !== 1) {
            throw URLException::invalidArgument(
                sprintf('"%s" is not a version number such as "1.2" or "1.2.3".', $version),
            );
        }
        $full = implode('.', array_pad(explode('.', $m[1]), 3, '0')) . ($m[2] ?? '');

        return match ($operator) {
            '<', '<=', '>', '>=', '==', '!=' => version_compare(self::VERSION, $full, $operator),
            default => throw URLException::invalidArgument(
                sprintf('Unknown version operator "%s"; use <, <=, >, >=, == or !=.', $operator),
            ),
        };
    }

    // ------------------------------------------------------------------
    // Configuration
    // ------------------------------------------------------------------

    /**
     * The shared services, created with defaults on first use.
     */
    public static function services(): Services
    {
        return self::$services ??= Services::create();
    }

    /**
     * Replaces the shared services; null restores the defaults on next use.
     */
    public static function useServices(?Services $services): void
    {
        self::$services = $services;
    }

    public static function setResolver(URLResolverInterface $resolver): void
    {
        self::$services = self::services()->withResolver($resolver);
    }

    public static function resolver(): URLResolverInterface
    {
        return self::services()->resolver;
    }

    // ------------------------------------------------------------------
    // Fluent API entry point
    // ------------------------------------------------------------------

    /**
     * An immutable UrlKitBuilder that uses the same services as this facade.
     *
     * @throws InvalidURLException
     */
    public static function make(string|Stringable $url = ''): UrlKitBuilder
    {
        return UrlKitBuilder::make($url, self::services());
    }

    // ------------------------------------------------------------------
    // A. URL information
    // ------------------------------------------------------------------

    /**
     * The current request URL without query string.
     */
    public static function current(): ?string
    {
        return self::resolver()->current();
    }

    /**
     * The current request URL with query string.
     */
    public static function full(): ?string
    {
        return self::resolver()->full();
    }

    /**
     * The previous URL (Referer), or $default. Client-controlled: validate before redirecting to it.
     */
    public static function previous(?string $default = null): ?string
    {
        return self::resolver()->previous() ?? $default;
    }

    /**
     * Application root URL without trailing slash ("https://example.com/app").
     */
    public static function root(): ?string
    {
        return self::resolver()->root();
    }

    /**
     * Application home page: the root with a trailing slash ("https://example.com/app/").
     */
    public static function home(): ?string
    {
        $root = self::root();

        return $root === null ? null : $root . '/';
    }

    /**
     * Scheme and authority as written ("https://user@Example.com:8080"), without path, query and
     * fragment. Defaults to the current request URL. Null when there is no authority.
     */
    public static function base(string|Stringable|null $url = null): ?string
    {
        $components = self::componentsOrCurrent($url);
        if ($components === null || $components->host() === null) {
            return null;
        }

        return $components->withPath('')->withoutQuery()->withoutFragment()->toString();
    }

    /**
     * Normalized origin ("https://example.com"), or null for URLs without one.
     * Defaults to the current request URL.
     */
    public static function origin(string|Stringable|null $url = null): ?string
    {
        return self::componentsOrCurrent($url)?->origin()?->toString();
    }

    public static function scheme(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->scheme();
    }

    /**
     * The host as written; IPv6 hosts keep their brackets ("[::1]").
     */
    public static function host(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->host();
    }

    /**
     * The normalized hostname: lowercase, punycode, no trailing dot; IPv6 without brackets.
     */
    public static function hostname(string|Stringable $url): ?string
    {
        return self::services()->domains->extractHostname(self::parseOrFail($url));
    }

    /**
     * The registrable domain ("example.co.uk" for "shop.example.co.uk"), using the Public Suffix List.
     */
    public static function domain(string|Stringable $url): ?string
    {
        return self::services()->domains->extractDomain(self::parseOrFail($url));
    }

    /**
     * The explicit port; with $effective, the scheme default when none is written.
     */
    public static function port(string|Stringable $url, bool $effective = false): ?int
    {
        $components = self::parseOrFail($url);

        return $effective ? $components->effectivePort() : $components->port();
    }

    public static function path(string|Stringable $url): string
    {
        return self::parseOrFail($url)->path();
    }

    /**
     * The raw query string without "?", or null when the URL has no query.
     */
    public static function query(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->query();
    }

    public static function fragment(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->fragment();
    }

    public static function username(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->username();
    }

    public static function password(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->password();
    }

    /**
     * "[userinfo@]host[:port]", or null without an authority.
     */
    public static function authority(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->authority();
    }

    /**
     * Decoded, non-empty path segments.
     *
     * @return list<string>
     */
    public static function segments(string|Stringable $url): array
    {
        return self::services()->paths->segments(self::parseOrFail($url));
    }

    /**
     * A decoded path segment by 1-based index; negative indexes count from the end.
     */
    public static function segment(string|Stringable $url, int $index, ?string $default = null): ?string
    {
        return self::services()->paths->segment(self::parseOrFail($url), $index, $default);
    }

    public static function firstSegment(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->toPath()->firstSegment();
    }

    public static function lastSegment(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->toPath()->lastSegment();
    }

    /**
     * The decoded last segment, unless the path ends with "/".
     */
    public static function filename(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->toPath()->filename();
    }

    public static function extension(string|Stringable $url): ?string
    {
        return self::parseOrFail($url)->toPath()->extension();
    }

    /**
     * The path without its last segment: "/a/b/c.txt" gives "/a/b".
     */
    public static function directory(string|Stringable $url): string
    {
        return self::parseOrFail($url)->toPath()->directory();
    }

    /**
     * Parses a URL; null when it is invalid.
     */
    public static function parse(string|Stringable $url): ?URLComponents
    {
        try {
            return URLComponents::from($url);
        } catch (InvalidURLException) {
            return null;
        }
    }

    /**
     * @throws InvalidURLException
     */
    public static function parseOrFail(string|Stringable $url): URLComponents
    {
        return $url instanceof UrlKitBuilder ? $url->toComponents() : URLComponents::from($url);
    }

    /**
     * A detailed breakdown of a URL: raw components and derived values. Passwords are masked
     * so the result can be logged safely.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidURLException
     */
    public static function inspect(string|Stringable $url): array
    {
        $c = self::parseOrFail($url);
        $domains = self::services()->domains;
        $path = $c->toPath();
        $masked = $c->password() === null ? $c : $c->withUserInfo($c->username(), '********');

        return [
            'url' => $masked->toString(),
            'scheme' => $c->scheme(),
            'username' => $c->username(),
            'password' => $c->password() === null ? null : '********',
            'host' => $c->host(),
            'hostname' => $domains->extractHostname($c),
            'domain' => $domains->extractDomain($c),
            'subdomain' => $domains->extractSubdomain($c),
            'public_suffix' => $domains->extractPublicSuffix($c),
            'tld' => $domains->extractTLD($c),
            'ip' => $domains->extractIPAddress($c),
            'port' => $c->port(),
            'effective_port' => $c->effectivePort(),
            'authority' => $masked->authority(),
            'origin' => self::originOf($c),
            'path' => $c->path(),
            'segments' => $path->segments(),
            'filename' => $path->filename(),
            'extension' => $path->extension(),
            'query' => $c->query(),
            'query_parameters' => $c->toQuery()->toArray(),
            'fragment' => $c->fragment(),
        ];
    }

    /**
     * Boolean facts and counts about a URL, useful for logging, routing or analytics.
     *
     * @return array<string, bool|int|string|null>
     *
     * @throws InvalidURLException
     */
    public static function metadata(string|Stringable $url): array
    {
        $c = self::parseOrFail($url);
        $v = self::services()->validator;

        return [
            'valid' => $v->isValid($c),
            'absolute' => $c->isAbsolute(),
            'relative' => $c->isRelative(),
            'protocol_relative' => $c->isProtocolRelative(),
            'scheme' => $c->scheme() === null ? null : strtolower($c->scheme()),
            'secure' => $v->isSecure($c),
            'has_credentials' => $c->hasCredentials(),
            'has_port' => $c->hasPort(),
            'has_query' => $c->hasQuery(),
            'has_fragment' => $c->hasFragment(),
            'is_ip' => $v->isIPv4($c) || $v->isIPv6($c),
            'is_ipv4' => $v->isIPv4($c),
            'is_ipv6' => $v->isIPv6($c),
            'is_local' => $v->isLocal($c),
            'depth' => $c->toPath()->depth(),
            'query_count' => $c->toQuery()->count(),
            'length' => strlen($c->toString()),
        ];
    }

    // ------------------------------------------------------------------
    // B. Creation and manipulation
    // ------------------------------------------------------------------

    /**
     * An absolute URL for a path under the application root (Laravel's url()->to() semantics):
     * the path is appended to the root, including its base path. Absolute URLs are kept as they are.
     *
     * @param array<array-key, mixed> $query  Parameters set on the result
     * @param bool|null               $secure Force https (true) or http (false)
     *
     * @throws URLException when no application root is available
     */
    public static function to(string|Stringable $path = '', array $query = [], ?bool $secure = null): string
    {
        return self::services()->builder->to(self::root(), self::parseOrFail($path), $query, $secure)->toString();
    }

    /**
     * Builds a URL from plain parts (see Builder::build() for the accepted keys).
     *
     * @param array<string, mixed> $parts
     */
    public static function build(array $parts): string
    {
        return self::services()->builder->build($parts)->toString();
    }

    /**
     * Appends path parts to a URL's path with exactly one "/" between them.
     */
    public static function join(string|Stringable $base, string|int ...$paths): string
    {
        return self::services()->builder->join(self::parseOrFail($base), ...$paths)->toString();
    }

    /**
     * Alias of join(): concat('https://example.com/', '/api/', 'v1') gives "https://example.com/api/v1".
     */
    public static function concat(string|Stringable $base, string|int ...$paths): string
    {
        return self::join($base, ...$paths);
    }

    /**
     * Alias of appendPath().
     */
    public static function append(string|Stringable $url, string ...$paths): string
    {
        return self::appendPath($url, ...$paths);
    }

    /**
     * Alias of prependPath().
     */
    public static function prepend(string|Stringable $url, string $path): string
    {
        return self::prependPath($url, $path);
    }

    public static function withScheme(string|Stringable $url, ?string $scheme): string
    {
        return self::services()->builder->withScheme(self::parseOrFail($url), $scheme)->toString();
    }

    public static function withHost(string|Stringable $url, ?string $host): string
    {
        return self::services()->builder->withHost(self::parseOrFail($url), $host)->toString();
    }

    public static function withPort(string|Stringable $url, ?int $port): string
    {
        return self::services()->builder->withPort(self::parseOrFail($url), $port)->toString();
    }

    /**
     * Sets the path from plain text (encoded where needed).
     */
    public static function withPath(string|Stringable $url, string $path): string
    {
        return self::services()->builder->withPath(self::parseOrFail($url), $path)->toString();
    }

    /**
     * Replaces the whole query with a parameter array or a query string; null removes it.
     *
     * @param string|array<array-key, mixed>|null $query
     */
    public static function withQuery(string|Stringable $url, string|array|null $query): string
    {
        return self::services()->builder->withQuery(self::parseOrFail($url), $query)->toString();
    }

    public static function withFragment(string|Stringable $url, ?string $fragment): string
    {
        return self::services()->builder->withFragment(self::parseOrFail($url), $fragment)->toString();
    }

    public static function withoutQuery(string|Stringable $url): string
    {
        return self::parseOrFail($url)->withoutQuery()->toString();
    }

    public static function withoutFragment(string|Stringable $url): string
    {
        return self::parseOrFail($url)->withoutFragment()->toString();
    }

    public static function withoutCredentials(string|Stringable $url): string
    {
        return self::parseOrFail($url)->withoutCredentials()->toString();
    }

    /**
     * Resolves a reference against an absolute base URL exactly like a browser (RFC 3986 section 5.2).
     */
    public static function resolve(string|Stringable $base, string|Stringable $reference): string
    {
        return self::services()->builder->resolve(self::parseOrFail($base), self::parseOrFail($reference))->toString();
    }

    /**
     * Resolves a reference against $base, or against the application root when omitted.
     * Unlike to(), "/x" resolves to the host root, as in a browser.
     *
     * @throws URLException when $base is omitted and no application root is available
     */
    public static function absolute(string|Stringable $reference, string|Stringable|null $base = null): string
    {
        return self::resolve($base ?? self::rootDirectory() ?? self::requireRoot(), $reference);
    }

    /**
     * The shortest relative reference from $base (default: the current URL) to $url.
     *
     * @throws URLException when $base is omitted and no current URL is available
     */
    public static function relative(string|Stringable $url, string|Stringable|null $base = null): string
    {
        $base ??= self::current() ?? throw new URLException(
            'No current URL is available; pass a base URL to relative().',
        );

        return self::services()->builder->relative(self::parseOrFail($url), self::parseOrFail($base))->toString();
    }

    // ------------------------------------------------------------------
    // C. Validation (syntax only; see the security layer for safety checks)
    // ------------------------------------------------------------------

    /**
     * A valid absolute URL; optionally restricted to the given schemes.
     *
     * @param list<string>|null $schemes
     */
    public static function isValid(string|Stringable $url, ?array $schemes = null): bool
    {
        return self::services()->validator->isValid(self::input($url), $schemes);
    }

    /**
     * Any valid absolute or relative URI reference.
     */
    public static function isValidReference(string|Stringable $url): bool
    {
        return self::services()->validator->isValidReference(self::input($url));
    }

    public static function isAbsolute(string|Stringable $url): bool
    {
        return self::services()->validator->isAbsolute(self::input($url));
    }

    public static function isRelative(string|Stringable $url): bool
    {
        return self::services()->validator->isRelative(self::input($url));
    }

    /**
     * Scheme is https, wss or ftps.
     */
    public static function isSecure(string|Stringable $url): bool
    {
        return self::services()->validator->isSecure(self::input($url));
    }

    /**
     * Scheme is exactly "http".
     */
    public static function isHTTP(string|Stringable $url): bool
    {
        return self::services()->validator->isHTTP(self::input($url));
    }

    public static function isHTTPS(string|Stringable $url): bool
    {
        return self::services()->validator->isHTTPS(self::input($url));
    }

    /**
     * Whether the URL points to another host than $base (default: the application root).
     *
     * @throws URLException when $base is omitted and no application root is available
     */
    public static function isExternal(string|Stringable $url, string|Stringable|null $base = null): bool
    {
        return self::services()->validator->isExternal(self::input($url), self::input($base ?? self::requireRoot()));
    }

    /**
     * @throws URLException when $base is omitted and no application root is available
     */
    public static function isInternal(string|Stringable $url, string|Stringable|null $base = null): bool
    {
        return self::services()->validator->isInternal(self::input($url), self::input($base ?? self::requireRoot()));
    }

    public static function isSameHost(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->validator->isSameHost(self::input($a), self::input($b));
    }

    /**
     * Same registrable domain ("a.example.com" and "b.example.com").
     */
    public static function isSameDomain(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->validator->isSameDomain(self::input($a), self::input($b));
    }

    public static function isSameOrigin(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->validator->isSameOrigin(self::input($a), self::input($b));
    }

    public static function hasQuery(string|Stringable $url, ?string $key = null): bool
    {
        return self::services()->validator->hasQuery(self::input($url), $key);
    }

    public static function hasFragment(string|Stringable $url): bool
    {
        return self::services()->validator->hasFragment(self::input($url));
    }

    public static function hasPort(string|Stringable $url): bool
    {
        return self::services()->validator->hasPort(self::input($url));
    }

    public static function hasCredentials(string|Stringable $url): bool
    {
        return self::services()->validator->hasCredentials(self::input($url));
    }

    /**
     * @param string|list<string>|null $extensions
     */
    public static function hasExtension(string|Stringable $url, string|array|null $extensions = null): bool
    {
        return self::services()->validator->hasExtension(self::input($url), $extensions);
    }

    /**
     * Localhost names, loopback or unspecified addresses. Accepts a URL or a bare host.
     */
    public static function isLocal(string|Stringable $urlOrHost): bool
    {
        return self::services()->validator->isLocal(self::input($urlOrHost));
    }

    public static function isIPv4(string|Stringable $urlOrHost): bool
    {
        return self::services()->validator->isIPv4(self::input($urlOrHost));
    }

    public static function isIPv6(string|Stringable $urlOrHost): bool
    {
        return self::services()->validator->isIPv6(self::input($urlOrHost));
    }

    /**
     * Loopback address (including IPv4-mapped and numeric forms) or a localhost name.
     */
    public static function isLoopback(string|Stringable $urlOrHost): bool
    {
        return self::services()->validator->isLoopback(self::input($urlOrHost));
    }

    // ------------------------------------------------------------------
    // D. Query management
    // ------------------------------------------------------------------

    public static function getQuery(string|Stringable $url, string $key, mixed $default = null): mixed
    {
        return self::services()->queries->get(self::parseOrFail($url), $key, $default);
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function getQueries(string|Stringable $url): array
    {
        return self::services()->queries->all(self::parseOrFail($url));
    }

    /**
     * Appends parameters; existing ones are kept (repeated keys allowed).
     *
     * @param string|array<array-key, mixed> $key
     */
    public static function addQuery(string|Stringable $url, string|array $key, mixed $value = null): string
    {
        return self::services()->queries->add(self::parseOrFail($url), $key, $value)->toString();
    }

    /**
     * Sets parameters, replacing every existing occurrence.
     *
     * @param string|array<array-key, mixed> $key
     */
    public static function setQuery(string|Stringable $url, string|array $key, mixed $value = null): string
    {
        return self::services()->queries->set(self::parseOrFail($url), $key, $value)->toString();
    }

    /**
     * Sets only parameters that already exist.
     *
     * @param string|array<array-key, mixed> $key
     */
    public static function updateQuery(string|Stringable $url, string|array $key, mixed $value = null): string
    {
        return self::services()->queries->update(self::parseOrFail($url), $key, $value)->toString();
    }

    /**
     * Deep-merges parameters (nested arrays merged recursively).
     *
     * @param array<array-key, mixed> $parameters
     */
    public static function mergeQuery(string|Stringable $url, array $parameters): string
    {
        return self::services()->queries->merge(self::parseOrFail($url), $parameters)->toString();
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public static function replaceQuery(string|Stringable $url, array $parameters): string
    {
        return self::services()->queries->replace(self::parseOrFail($url), $parameters)->toString();
    }

    /**
     * @param string|list<string> $keys
     */
    public static function removeQuery(string|Stringable $url, string|array $keys): string
    {
        return self::services()->queries->remove(self::parseOrFail($url), $keys)->toString();
    }

    public static function clearQuery(string|Stringable $url): string
    {
        return self::services()->queries->clear(self::parseOrFail($url))->toString();
    }

    public static function hasQueryKey(string|Stringable $url, string $key): bool
    {
        return self::services()->queries->has(self::parseOrFail($url), $key);
    }

    public static function queryCount(string|Stringable $url): int
    {
        return self::services()->queries->count(self::parseOrFail($url));
    }

    /**
     * @return list<string>
     */
    public static function queryKeys(string|Stringable $url): array
    {
        return self::services()->queries->keys(self::parseOrFail($url));
    }

    /**
     * @return list<mixed>
     */
    public static function queryValues(string|Stringable $url): array
    {
        return self::services()->queries->values(self::parseOrFail($url));
    }

    /**
     * The raw query string without "?", or "" when there is none.
     */
    public static function queryString(string|Stringable $url): string
    {
        return self::services()->queries->queryString(self::parseOrFail($url));
    }

    /**
     * @param list<string> $keys
     */
    public static function onlyQuery(string|Stringable $url, array $keys): string
    {
        return self::services()->queries->only(self::parseOrFail($url), $keys)->toString();
    }

    /**
     * @param list<string> $keys
     */
    public static function exceptQuery(string|Stringable $url, array $keys): string
    {
        return self::services()->queries->except(self::parseOrFail($url), $keys)->toString();
    }

    /**
     * @param callable(mixed $value, string $key): bool $callback
     */
    public static function filterQuery(string|Stringable $url, callable $callback): string
    {
        return self::services()->queries->filter(self::parseOrFail($url), $callback)->toString();
    }

    /**
     * @param (callable(string $a, string $b): int)|null $comparator
     */
    public static function sortQuery(string|Stringable $url, ?callable $comparator = null): string
    {
        return self::services()->queries->sort(self::parseOrFail($url), $comparator)->toString();
    }

    public static function renameQuery(string|Stringable $url, string $from, string $to): string
    {
        return self::services()->queries->rename(self::parseOrFail($url), $from, $to)->toString();
    }

    public static function toggleQuery(string|Stringable $url, string $key, mixed $value = null): string
    {
        return self::services()->queries->toggle(self::parseOrFail($url), $key, $value)->toString();
    }

    // ------------------------------------------------------------------
    // E. Path management
    // ------------------------------------------------------------------

    public static function appendPath(string|Stringable $url, string ...$paths): string
    {
        return self::services()->paths->appendPath(self::parseOrFail($url), ...$paths)->toString();
    }

    /**
     * Alias of appendPath().
     */
    public static function addPath(string|Stringable $url, string ...$paths): string
    {
        return self::appendPath($url, ...$paths);
    }

    public static function prependPath(string|Stringable $url, string $path): string
    {
        return self::services()->paths->prependPath(self::parseOrFail($url), $path)->toString();
    }

    /**
     * Removes a segment (or sequence "api/v1") everywhere, or the segment at a 1-based position.
     */
    public static function removePath(string|Stringable $url, string|int $segment): string
    {
        return self::services()->paths->removePath(self::parseOrFail($url), $segment)->toString();
    }

    /**
     * Replaces whole segments: replacePath($url, 'v1', 'v2').
     */
    public static function replacePath(string|Stringable $url, string $search, string $replace): string
    {
        return self::services()->paths->replacePath(self::parseOrFail($url), $search, $replace)->toString();
    }

    /**
     * RFC-safe: dot segments removed, percent-encoding normalized.
     */
    public static function normalizePath(string|Stringable $url): string
    {
        return self::services()->paths->normalizePath(self::parseOrFail($url))->toString();
    }

    /**
     * Opinionated: normalizePath() plus duplicate slashes collapsed and trailing slash removed.
     */
    public static function cleanPath(string|Stringable $url): string
    {
        return self::services()->paths->cleanPath(self::parseOrFail($url))->toString();
    }

    public static function trimPath(string|Stringable $url): string
    {
        return self::services()->paths->trimPath(self::parseOrFail($url))->toString();
    }

    /**
     * Alias of segments().
     *
     * @return list<string>
     */
    public static function pathSegments(string|Stringable $url): array
    {
        return self::segments($url);
    }

    public static function pathDepth(string|Stringable $url): int
    {
        return self::services()->paths->depth(self::parseOrFail($url));
    }

    public static function pathContains(string|Stringable $url, string $needle): bool
    {
        return self::services()->paths->contains(self::parseOrFail($url), $needle);
    }

    public static function pathStartsWith(string|Stringable $url, string $prefix): bool
    {
        return self::services()->paths->startsWith(self::parseOrFail($url), $prefix);
    }

    public static function pathEndsWith(string|Stringable $url, string $suffix): bool
    {
        return self::services()->paths->endsWith(self::parseOrFail($url), $suffix);
    }

    public static function addLeadingSlash(string|Stringable $url): string
    {
        return self::services()->paths->addLeadingSlash(self::parseOrFail($url))->toString();
    }

    /**
     * A URL with a host always keeps its leading slash.
     */
    public static function removeLeadingSlash(string|Stringable $url): string
    {
        return self::services()->paths->removeLeadingSlash(self::parseOrFail($url))->toString();
    }

    public static function addTrailingSlash(string|Stringable $url): string
    {
        return self::services()->paths->addTrailingSlash(self::parseOrFail($url))->toString();
    }

    public static function removeTrailingSlash(string|Stringable $url): string
    {
        return self::services()->paths->removeTrailingSlash(self::parseOrFail($url))->toString();
    }

    /**
     * Removes "." and ".." segments (RFC 3986 section 5.2.4).
     */
    public static function removeDotSegments(string|Stringable $url): string
    {
        return self::services()->normalizer->removeDotSegments(self::parseOrFail($url))->toString();
    }

    // ------------------------------------------------------------------
    // F. Encoding (these operate on component strings, not whole URLs)
    // ------------------------------------------------------------------

    /**
     * Form encoding: spaces become "+".
     */
    public static function encode(string $value): string
    {
        return self::services()->encoder->encode($value);
    }

    public static function decode(string $value): string
    {
        return self::services()->encoder->decode($value);
    }

    /**
     * RFC 3986 encoding: spaces become "%20".
     */
    public static function rawEncode(string $value): string
    {
        return self::services()->encoder->rawEncode($value);
    }

    public static function rawDecode(string $value): string
    {
        return self::services()->encoder->rawDecode($value);
    }

    /**
     * Encodes disallowed characters in a query string, keeping "&" and "=".
     */
    public static function encodeQuery(string $query): string
    {
        return self::services()->encoder->encodeQuery($query);
    }

    public static function decodeQuery(string $query): string
    {
        return self::services()->encoder->decodeQuery($query);
    }

    public static function encodeSegment(string $segment): string
    {
        return self::services()->encoder->encodeSegment($segment);
    }

    public static function decodeSegment(string $segment): string
    {
        return self::services()->encoder->decodeSegment($segment);
    }

    public static function encodePath(string $path): string
    {
        return self::services()->encoder->encodePath($path);
    }

    /**
     * Decodes a path for display; "%2F" stays encoded.
     */
    public static function decodePath(string $path): string
    {
        return self::services()->encoder->decodePath($path);
    }

    public static function encodeFragment(string $fragment): string
    {
        return self::services()->encoder->encodeFragment($fragment);
    }

    public static function decodeFragment(string $fragment): string
    {
        return self::services()->encoder->decodeFragment($fragment);
    }

    // ------------------------------------------------------------------
    // G. Domain management (URL or bare host accepted)
    // ------------------------------------------------------------------

    /**
     * Registrable domain ("example.co.uk"); null for IPs and public suffixes.
     */
    public static function extractDomain(string|Stringable $urlOrHost, bool $includePrivate = true): ?string
    {
        return self::services()->domains->extractDomain(self::input($urlOrHost), $includePrivate);
    }

    /**
     * Alias of extractDomain().
     */
    public static function extractRootDomain(string|Stringable $urlOrHost, bool $includePrivate = true): ?string
    {
        return self::services()->domains->extractRootDomain(self::input($urlOrHost), $includePrivate);
    }

    public static function extractHostname(string|Stringable $urlOrHost): ?string
    {
        return self::services()->domains->extractHostname(self::input($urlOrHost));
    }

    public static function extractSubdomain(string|Stringable $urlOrHost, bool $includePrivate = true): ?string
    {
        return self::services()->domains->extractSubdomain(self::input($urlOrHost), $includePrivate);
    }

    public static function extractPublicSuffix(string|Stringable $urlOrHost, bool $includePrivate = true): ?string
    {
        return self::services()->domains->extractPublicSuffix(self::input($urlOrHost), $includePrivate);
    }

    /**
     * The last label ("uk"); not the public suffix ("co.uk").
     */
    public static function extractTLD(string|Stringable $urlOrHost): ?string
    {
        return self::services()->domains->extractTLD(self::input($urlOrHost));
    }

    /**
     * The IP a browser would connect to ("2130706433" gives "127.0.0.1"); null for hostnames.
     */
    public static function extractIPAddress(string|Stringable $urlOrHost): ?string
    {
        return self::services()->domains->extractIPAddress(self::input($urlOrHost));
    }

    /**
     * @throws InvalidURLException when the value is not a valid host
     */
    public static function normalizeDomain(string $host): string
    {
        return self::services()->domains->normalizeDomain($host);
    }

    /**
     * Same registrable domain.
     */
    public static function compareDomain(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->domains->compareDomain(self::input($a), self::input($b));
    }

    public static function isPrivateIPAddress(string|Stringable $urlOrHost): bool
    {
        return self::services()->domains->isPrivateIPAddress(self::input($urlOrHost));
    }

    public static function isPublicIPAddress(string|Stringable $urlOrHost): bool
    {
        return self::services()->domains->isPublicIPAddress(self::input($urlOrHost));
    }

    public static function toPunycode(string $host): string
    {
        return self::services()->domains->toPunycode($host);
    }

    public static function toUnicode(string $host): string
    {
        return self::services()->domains->toUnicode($host);
    }

    // ------------------------------------------------------------------
    // H. Normalization
    // ------------------------------------------------------------------

    /**
     * RFC 3986 safe normalization; never sorts the query or drops anything meaningful.
     */
    public static function normalize(string|Stringable $url): string
    {
        return self::services()->normalizer->normalize(self::parseOrFail($url))->toString();
    }

    /**
     * normalize() plus punycode host, collapsed slashes, no tracking parameters, empty "?" or fragment.
     */
    public static function canonicalize(string|Stringable $url, bool $sortQuery = false): string
    {
        return self::services()->normalizer->canonicalize(self::parseOrFail($url), $sortQuery)->toString();
    }

    /**
     * Alias of canonicalize().
     */
    public static function canonical(string|Stringable $url, bool $sortQuery = false): string
    {
        return self::canonicalize($url, $sortQuery);
    }

    public static function isCanonical(string|Stringable $url, bool $sortQuery = false): bool
    {
        return self::services()->normalizer->isCanonical(self::input($url), $sortQuery);
    }

    public static function isNormalized(string|Stringable $url): bool
    {
        return self::services()->normalizer->isNormalized(self::input($url));
    }

    public static function lowercaseHost(string|Stringable $url): string
    {
        return self::services()->normalizer->lowercaseHost(self::parseOrFail($url))->toString();
    }

    public static function normalizeScheme(string|Stringable $url): string
    {
        return self::services()->normalizer->normalizeScheme(self::parseOrFail($url))->toString();
    }

    public static function removeDefaultPort(string|Stringable $url): string
    {
        return self::services()->normalizer->removeDefaultPort(self::parseOrFail($url))->toString();
    }

    public static function removeDuplicateSlashes(string|Stringable $url): string
    {
        return self::services()->normalizer->removeDuplicateSlashes(self::parseOrFail($url))->toString();
    }

    public static function removeWWW(string|Stringable $url): string
    {
        return self::services()->normalizer->removeWWW(self::parseOrFail($url))->toString();
    }

    public static function addWWW(string|Stringable $url): string
    {
        return self::services()->normalizer->addWWW(self::parseOrFail($url))->toString();
    }

    /**
     * Drops an empty "?"; parameters are untouched (see removeEmptyParameters()).
     */
    public static function removeEmptyQuery(string|Stringable $url): string
    {
        return self::services()->normalizer->removeEmptyQuery(self::parseOrFail($url))->toString();
    }

    public static function removeEmptyParameters(string|Stringable $url): string
    {
        return self::services()->normalizer->removeEmptyParameters(self::parseOrFail($url))->toString();
    }

    /**
     * @param list<string>|null $parameters Overrides the configured tracking parameters
     */
    public static function removeTrackingParameters(string|Stringable $url, ?array $parameters = null): string
    {
        return self::services()->normalizer->removeTrackingParameters(self::parseOrFail($url), $parameters)->toString();
    }

    /**
     * Stable sort of query parameters by name.
     */
    public static function sortParameters(string|Stringable $url): string
    {
        return self::services()->normalizer->sortQuery(self::parseOrFail($url))->toString();
    }

    public static function normalizeEncoding(string|Stringable $url): string
    {
        return self::services()->normalizer->normalizeEncoding(self::parseOrFail($url))->toString();
    }

    // ------------------------------------------------------------------
    // I. Comparison
    // ------------------------------------------------------------------

    /**
     * Exact equality of the URLs as written (no normalization).
     */
    public static function equals(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->comparison->equals(self::input($a), self::input($b));
    }

    /**
     * Equality after normalize(); optionally ignoring query order and/or the fragment.
     */
    public static function equivalent(
        string|Stringable $a,
        string|Stringable $b,
        bool $ignoreQueryOrder = false,
        bool $ignoreFragment = false,
    ): bool {
        return self::services()->comparison->equivalent(
            self::input($a),
            self::input($b),
            $ignoreQueryOrder,
            $ignoreFragment,
        );
    }

    /**
     * Plain string test on the URL as written; not a security check.
     */
    public static function contains(string|Stringable $url, string $needle): bool
    {
        return self::services()->comparison->contains(self::input($url), $needle);
    }

    /**
     * Plain string test on the URL as written; not a security check
     * ("https://example.com.evil.com" starts with "https://example.com").
     */
    public static function startsWith(string|Stringable $url, string $prefix): bool
    {
        return self::services()->comparison->startsWith(self::input($url), $prefix);
    }

    public static function endsWith(string|Stringable $url, string $suffix): bool
    {
        return self::services()->comparison->endsWith(self::input($url), $suffix);
    }

    /**
     * Wildcard match on the URL as written: "*" never crosses "/", "?", "#" or "@"; "**" matches anything.
     *
     * @param string|list<string> $patterns
     */
    public static function matches(string|Stringable $url, string|array $patterns): bool
    {
        return self::services()->comparison->matches(self::input($url), $patterns);
    }

    /**
     * Equal paths after normalization.
     */
    public static function comparePath(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->comparison->comparePath(self::input($a), self::input($b));
    }

    /**
     * Same scheme, host and effective port.
     */
    public static function compareOrigin(string|Stringable $a, string|Stringable $b): bool
    {
        return self::services()->comparison->compareOrigin(self::input($a), self::input($b));
    }

    /**
     * Equal decoded query parameters; order matters unless $ignoreOrder.
     */
    public static function compareQuery(string|Stringable $a, string|Stringable $b, bool $ignoreOrder = false): bool
    {
        return self::services()->comparison->compareQuery(self::input($a), self::input($b), $ignoreOrder);
    }

    /**
     * Component differences, each as ['from' => ..., 'to' => ...]; passwords masked;
     * a "parameters" entry details query changes.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws InvalidURLException
     */
    public static function diff(string|Stringable $from, string|Stringable $to): array
    {
        return self::services()->comparison->diff(self::parseOrFail($from), self::parseOrFail($to));
    }

    // ------------------------------------------------------------------
    // K. Security (policy checks; no network access except checkResolved())
    // ------------------------------------------------------------------

    /**
     * Checks a URL against a policy (default: the configured one) and lists every violation.
     */
    public static function checkURL(string|Stringable $url, ?SecurityPolicy $policy = null): SecurityResult
    {
        return self::services()->security->check(self::input($url), $policy);
    }

    public static function isSafeURL(string|Stringable $url, ?SecurityPolicy $policy = null): bool
    {
        return self::services()->security->isSafeURL(self::input($url), $policy);
    }

    /**
     * The URL if it passes the policy, otherwise $fallback.
     */
    public static function safeURL(
        string|Stringable $url,
        ?string $fallback = null,
        ?SecurityPolicy $policy = null,
    ): ?string {
        return self::services()->security->safeURL(self::input($url), $fallback, $policy);
    }

    /**
     * @throws UnsafeURLException
     */
    public static function assertSafeURL(string|Stringable $url, ?SecurityPolicy $policy = null): string
    {
        return self::services()->security->assertSafe(self::input($url), $policy)->toString();
    }

    /**
     * Policy check plus DNS resolution (the only method that performs network access).
     * Connect only to the returned resolvedAddresses() to prevent DNS rebinding.
     */
    public static function checkResolved(string|Stringable $url, ?SecurityPolicy $policy = null): SecurityResult
    {
        return self::services()->security->checkResolved(self::input($url), $policy);
    }

    /**
     * @param list<string>|null $schemes Defaults to the policy's allowed schemes
     */
    public static function isAllowedScheme(string|Stringable $url, ?array $schemes = null): bool
    {
        return self::services()->security->isAllowedScheme(self::input($url), $schemes);
    }

    /**
     * @param list<string> $patterns "example.com", "*.example.com", IP or CIDR
     */
    public static function isAllowedHost(string|Stringable $urlOrHost, array $patterns): bool
    {
        return self::services()->security->isAllowedHost(self::input($urlOrHost), $patterns);
    }

    /**
     * @param list<string> $patterns "example.com", "*.example.com", IP or CIDR
     */
    public static function isBlockedHost(string|Stringable $urlOrHost, array $patterns): bool
    {
        return self::services()->security->isBlockedHost(self::input($urlOrHost), $patterns);
    }

    /**
     * Makes a user-supplied link safe for an href, or returns $fallback. Escape the result for HTML.
     */
    public static function sanitizeURL(string $url, ?string $fallback = null, ?SecurityPolicy $policy = null): ?string
    {
        return self::services()->security->sanitizeURL($url, $fallback, $policy);
    }

    /**
     * Non-public host: private/loopback/link-local IPs (any notation), localhost, single-label and
     * special-use names. Syntactic only.
     */
    public static function isPrivateHost(string|Stringable $urlOrHost): bool
    {
        return self::services()->security->isPrivateHost(self::input($urlOrHost));
    }

    public static function isPublicHost(string|Stringable $urlOrHost): bool
    {
        return self::services()->security->isPublicHost(self::input($urlOrHost));
    }

    /**
     * A standard-notation IP that is globally routable (or any IP with $allowPrivate).
     */
    public static function validateIPAddress(string $ip, bool $allowPrivate = false): bool
    {
        return self::services()->security->validateIPAddress($ip, $allowPrivate);
    }

    /**
     * Open-redirect check: host-less references, or http(s) URLs to the base host (default: the
     * application root, when available) or one of $allowedHosts.
     *
     * @param list<string> $allowedHosts
     */
    public static function isSafeRedirect(
        string|Stringable $target,
        array $allowedHosts = [],
        string|Stringable|null $base = null,
    ): bool {
        $base ??= self::root();

        return self::services()->security->isSafeRedirect(
            self::input($target),
            $base === null ? null : self::input($base),
            $allowedHosts,
        );
    }

    /**
     * The target when isSafeRedirect() accepts it, otherwise $fallback.
     *
     * @param list<string> $allowedHosts
     */
    public static function safeRedirect(
        string|Stringable $target,
        string $fallback = '/',
        array $allowedHosts = [],
        string|Stringable|null $base = null,
    ): string {
        $base ??= self::root();

        return self::services()->security->safeRedirect(
            self::input($target),
            $fallback,
            $base === null ? null : self::input($base),
            $allowedHosts,
        );
    }

    // ------------------------------------------------------------------
    // J. Slugs
    // ------------------------------------------------------------------

    /**
     * Lowercase ASCII slug: "Héllo Wörld!" gives "hello-world".
     */
    public static function slug(string $text, string $separator = '-'): string
    {
        return self::services()->slugs->slug($text, $separator);
    }

    /**
     * Alias of slug().
     */
    public static function slugify(string $text, string $separator = '-'): string
    {
        return self::services()->slugs->slugify($text, $separator);
    }

    /**
     * Unicode-preserving slug for IRI paths: "ঢাকা শহর" gives "ঢাকা-শহর".
     */
    public static function sanitize(string $text, string $separator = '-'): string
    {
        return self::services()->slugs->sanitize($text, $separator);
    }

    public static function unslug(string $slug, string $separator = '-'): string
    {
        return self::services()->slugs->unslug($slug, $separator);
    }

    public static function isSlug(string $value, string $separator = '-'): bool
    {
        return self::services()->slugs->isSlug($value, $separator);
    }

    public static function transliterate(string $text): string
    {
        return self::services()->slugs->transliterate($text);
    }

    public static function slugToTitle(string $slug, string $separator = '-'): string
    {
        return self::services()->slugs->slugToTitle($slug, $separator);
    }

    // ------------------------------------------------------------------
    // L. SEO and tracking
    // ------------------------------------------------------------------

    /**
     * Absolute canonical URL for <link rel="canonical">; relative input is resolved against the
     * application root.
     */
    public static function canonicalUrl(string|Stringable|null $url = null, bool $sortQuery = false): string
    {
        $url ??= self::full() ?? throw new URLException('No current URL is available; pass one to canonicalUrl().');

        return self::services()->tracking->canonicalUrl(
            self::parseOrFail($url),
            self::rootDirectory(),
            $sortQuery,
        )->toString();
    }

    /**
     * The URL for og:url (canonical, http or https).
     */
    public static function openGraphUrl(string|Stringable|null $url = null): string
    {
        $url ??= self::full() ?? throw new URLException('No current URL is available; pass one to openGraphUrl().');

        return self::services()->tracking->openGraphUrl(self::parseOrFail($url), self::rootDirectory())->toString();
    }

    /**
     * The URL for another locale ("path", "query" or "subdomain" strategy).
     *
     * @param list<string> $locales Known locales, so an existing locale prefix is replaced
     */
    public static function alternateUrl(
        string|Stringable $url,
        string $locale,
        string $strategy = 'path',
        array $locales = [],
        string $parameter = 'lang',
    ): string {
        return self::services()->tracking->alternateUrl(
            self::parseOrFail($url),
            $locale,
            $strategy,
            $locales,
            $parameter,
        )->toString();
    }

    /**
     * hreflang code => URL for each locale, plus "x-default".
     *
     * @param list<string> $locales
     *
     * @return array<string, string>
     */
    public static function hreflang(
        string|Stringable $url,
        array $locales,
        string $strategy = 'path',
        ?string $default = null,
        string $parameter = 'lang',
    ): array {
        return self::services()->tracking->hreflang(self::parseOrFail($url), $locales, $strategy, $default, $parameter);
    }

    public static function addUTM(
        string|Stringable $url,
        ?string $source = null,
        ?string $medium = null,
        ?string $campaign = null,
        ?string $term = null,
        ?string $content = null,
        ?string $id = null,
    ): string {
        return self::services()->tracking->addUTM(
            self::parseOrFail($url),
            $source,
            $medium,
            $campaign,
            $term,
            $content,
            $id,
        )->toString();
    }

    /**
     * @return array<string, mixed> UTM values without the "utm_" prefix
     */
    public static function getUTM(string|Stringable $url): array
    {
        return self::services()->tracking->getUTM(self::parseOrFail($url));
    }

    public static function removeUTM(string|Stringable $url): string
    {
        return self::services()->tracking->removeUTM(self::parseOrFail($url))->toString();
    }

    /**
     * Removes every configured tracking parameter (alias of removeTrackingParameters()).
     *
     * @param list<string>|null $parameters
     */
    public static function stripTracking(string|Stringable $url, ?array $parameters = null): string
    {
        return self::services()->tracking->stripTracking(self::parseOrFail($url), $parameters)->toString();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public static function addTracking(string|Stringable $url, array $parameters): string
    {
        return self::services()->tracking->addTracking(self::parseOrFail($url), $parameters)->toString();
    }

    /**
     * @return array<string, mixed>
     */
    public static function getTracking(string|Stringable $url): array
    {
        return self::services()->tracking->getTracking(self::parseOrFail($url));
    }

    // ------------------------------------------------------------------
    // M. Templates
    // ------------------------------------------------------------------

    /**
     * A compiled RFC 6570 template (alias of compile()).
     */
    public static function template(string $template): URLTemplate
    {
        return self::services()->templates->compile($template);
    }

    public static function compile(string $template): URLTemplate
    {
        return self::services()->templates->compile($template);
    }

    /**
     * RFC 6570 expansion; undefined variables are omitted.
     *
     * @param array<string, mixed> $variables
     */
    public static function expand(string $template, array $variables = []): string
    {
        return self::services()->templates->expand($template, $variables);
    }

    /**
     * Like expand(), but throws when a variable is missing.
     *
     * @param array<string, mixed> $variables
     */
    public static function fill(string $template, array $variables): string
    {
        return self::services()->templates->fill($template, $variables);
    }

    /**
     * ":name" placeholders: interpolate('/users/:id', ['id' => 5]) gives "/users/5".
     *
     * @param array<string, mixed> $variables
     */
    public static function interpolate(string $template, array $variables): string
    {
        return self::services()->templates->interpolate($template, $variables);
    }

    /**
     * @return list<string>
     */
    public static function extractPlaceholders(string $template): array
    {
        return self::services()->templates->extractPlaceholders($template);
    }

    public static function hasPlaceholder(string $template, ?string $name = null): bool
    {
        return self::services()->templates->hasPlaceholder($template, $name);
    }

    // ------------------------------------------------------------------
    // N. Assets
    // ------------------------------------------------------------------

    public static function asset(string|Stringable $path, ?bool $secure = null): string
    {
        return self::services()->assets->asset($path, self::root(), $secure);
    }

    public static function secureAsset(string|Stringable $path): string
    {
        return self::services()->assets->secureAsset($path, self::root());
    }

    public static function image(string $path): string
    {
        return self::services()->assets->image($path, self::root());
    }

    public static function file(string $path): string
    {
        return self::services()->assets->file($path, self::root());
    }

    public static function media(string $path): string
    {
        return self::services()->assets->media($path, self::root());
    }

    public static function storage(string $path): string
    {
        return self::services()->assets->storage($path, self::root());
    }

    public static function public(string $path): string
    {
        return self::services()->assets->public($path, self::root());
    }

    public static function cdn(string $path): string
    {
        return self::services()->assets->cdn($path, self::root());
    }

    /**
     * asset() with "?v=<version>"; without a version the file modification time is used
     * (needs Config::$publicPath).
     */
    public static function versioned(string $path, string|int|null $version = null, string $parameter = 'v'): string
    {
        return self::services()->assets->versioned($path, $version, self::root(), $parameter);
    }

    public static function withCacheBuster(
        string|Stringable $url,
        string|int|null $value = null,
        string $parameter = 'v',
    ): string {
        return self::services()->assets->withCacheBuster(self::parseOrFail($url), $value, $parameter);
    }

    // ------------------------------------------------------------------
    // O. Protocol helpers
    // ------------------------------------------------------------------

    /**
     * @param string|list<string> $to
     * @param string|list<string> $cc
     * @param string|list<string> $bcc
     */
    public static function mailto(
        string|array $to,
        ?string $subject = null,
        ?string $body = null,
        string|array $cc = [],
        string|array $bcc = [],
    ): string {
        return self::services()->protocols->mailto($to, $subject, $body, $cc, $bcc);
    }

    public static function tel(string $number, ?string $extension = null): string
    {
        return self::services()->protocols->tel($number, $extension);
    }

    public static function sms(string $number, ?string $body = null): string
    {
        return self::services()->protocols->sms($number, $body);
    }

    public static function whatsapp(string $number, ?string $text = null): string
    {
        return self::services()->protocols->whatsapp($number, $text);
    }

    public static function telegram(string $username): string
    {
        return self::services()->protocols->telegram($username);
    }

    public static function ftp(
        string $host,
        string $path = '',
        ?string $username = null,
        ?string $password = null,
        ?int $port = null,
    ): string {
        return self::services()->protocols->ftp($host, $path, $username, $password, $port);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function websocket(string $hostOrUrl, string $path = '', array $query = []): string
    {
        return self::services()->protocols->websocket($hostOrUrl, $path, $query);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function secureWebsocket(string $hostOrUrl, string $path = '', array $query = []): string
    {
        return self::services()->protocols->secureWebsocket($hostOrUrl, $path, $query);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function deepLink(string $scheme, string $path = '', array $query = []): string
    {
        return self::services()->protocols->deepLink($scheme, $path, $query);
    }

    // ------------------------------------------------------------------
    // P. Signed and temporary URLs (needs Config::$signingKey)
    // ------------------------------------------------------------------

    /**
     * @param array<array-key, mixed> $parameters
     */
    public static function generateSignedURL(
        string|Stringable $url,
        array $parameters = [],
        DateTimeInterface|DateInterval|int|null $expiration = null,
    ): string {
        return self::services()->signatures->sign(self::parseOrFail($url), $parameters, $expiration)->toString();
    }

    /**
     * Valid signature (current or previous key) and not expired.
     */
    public static function verifySignature(string|Stringable $url): bool
    {
        return self::services()->signatures->verify(self::input($url));
    }

    /**
     * A signed URL that expires ($expiration: seconds from now, an interval or a time).
     *
     * @param array<array-key, mixed> $parameters
     */
    public static function temporary(
        string|Stringable $url,
        DateTimeInterface|DateInterval|int $expiration,
        array $parameters = [],
    ): string {
        return self::services()->signatures->temporary(self::parseOrFail($url), $expiration, $parameters)->toString();
    }

    /**
     * Whether the expiry has passed. Does not verify the signature.
     */
    public static function isExpired(string|Stringable $url): bool
    {
        return self::services()->signatures->isExpired(self::input($url));
    }

    public static function expireAt(string|Stringable $url): ?DateTimeImmutable
    {
        return self::services()->signatures->expireAt(self::input($url));
    }

    /**
     * A URL-safe random token from random_bytes().
     */
    public static function generateToken(int $bytes = 32): string
    {
        return self::services()->signatures->generateToken($bytes);
    }

    // ------------------------------------------------------------------
    // Q. Collections and extraction
    // ------------------------------------------------------------------

    /**
     * @param iterable<string|Stringable|URLComponents|UrlKitBuilder> $urls
     */
    public static function collect(iterable $urls = []): UrlKitCollection
    {
        return UrlKitCollection::make($urls, self::services());
    }

    /**
     * URLs found in text, as a collection.
     *
     * @param list<string> $schemes
     */
    public static function extract(string $text, array $schemes = ['http', 'https']): UrlKitCollection
    {
        return UrlKitCollection::make(self::services()->extraction->extractAll($text, $schemes), self::services());
    }

    /**
     * @param list<string> $schemes
     *
     * @return list<string>
     */
    public static function extractAll(string $text, array $schemes = ['http', 'https']): array
    {
        return self::services()->extraction->extractAll($text, $schemes);
    }

    /**
     * @param list<string> $schemes
     */
    public static function extractFirst(string $text, array $schemes = ['http', 'https']): ?string
    {
        return self::services()->extraction->extractFirst($text, $schemes);
    }

    /**
     * @return list<string>
     */
    public static function extractEmails(string $text): array
    {
        return self::services()->extraction->extractEmails($text);
    }

    /**
     * Unique registrable domains of the URLs in the text.
     *
     * @param list<string> $schemes
     *
     * @return list<string>
     */
    public static function extractDomains(string $text, array $schemes = ['http', 'https']): array
    {
        return self::services()->extraction->extractDomains($text, $schemes);
    }

    /**
     * @param string|callable(string): string $replacement
     * @param list<string>                    $schemes
     */
    public static function replaceURLs(
        string $text,
        string|callable $replacement,
        array $schemes = ['http', 'https'],
    ): string {
        return self::services()->extraction->replaceURLs($text, $replacement, $schemes);
    }

    /**
     * @param list<string> $schemes
     */
    public static function removeURLs(
        string $text,
        string $replacement = '',
        array $schemes = ['http', 'https'],
    ): string {
        return self::services()->extraction->removeURLs($text, $replacement, $schemes);
    }

    /**
     * Validity of each URL, keyed like the input.
     *
     * @param iterable<array-key, string|Stringable> $urls
     * @param list<string>|null                      $schemes
     *
     * @return array<array-key, bool>
     */
    public static function validateAll(iterable $urls, ?array $schemes = null): array
    {
        $results = [];
        foreach ($urls as $key => $url) {
            $results[$key] = self::isValid($url, $schemes);
        }

        return $results;
    }

    /**
     * normalize() of each URL, keyed like the input.
     *
     * @param iterable<array-key, string|Stringable> $urls
     *
     * @return array<array-key, string>
     *
     * @throws InvalidURLException when any URL is invalid
     */
    public static function normalizeAll(iterable $urls): array
    {
        $results = [];
        foreach ($urls as $key => $url) {
            $results[$key] = self::normalize($url);
        }

        return $results;
    }

    // ------------------------------------------------------------------
    // R. Optional network diagnostics (explicit only; SSRF-checked; needs ext-curl or a transport)
    // ------------------------------------------------------------------

    /**
     * Whether the URL answers (after redirects) with a status below 400. Never throws.
     * Default policy: SecurityPolicy::forOutboundRequests() (no private networks, ports 80/443).
     */
    public static function isReachable(string|Stringable $url, ?SecurityPolicy $policy = null): bool
    {
        return self::services()->network->isReachable(self::input($url), $policy);
    }

    /**
     * Status code of the URL itself (redirects not followed).
     *
     * @throws UnsafeURLException when the URL fails the security check
     */
    public static function httpStatus(string|Stringable $url, ?SecurityPolicy $policy = null): int
    {
        return self::services()->network->httpStatus(self::input($url), $policy);
    }

    /**
     * @return array<string, list<string>> Lowercase header names
     */
    public static function responseHeaders(string|Stringable $url, ?SecurityPolicy $policy = null): array
    {
        return self::services()->network->responseHeaders(self::input($url), $policy);
    }

    /**
     * Each hop from the URL to its final destination; every hop is security-checked.
     *
     * @return non-empty-list<array{url: string, status: int}>
     */
    public static function redirectChain(string|Stringable $url, ?SecurityPolicy $policy = null): array
    {
        return array_map(
            static fn (HttpResponse $response): array => $response->toArray(),
            self::services()->network->redirectChain(self::input($url), $policy),
        );
    }

    public static function finalURL(string|Stringable $url, ?SecurityPolicy $policy = null): string
    {
        return self::services()->network->finalURL(self::input($url), $policy);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Passes URLComponents through and converts other Stringables to strings, so services see
     * either a parsed URL or the raw text (predicates must not throw on unparseable input).
     */
    private static function input(string|Stringable $value): string|URLComponents
    {
        return match (true) {
            $value instanceof URLComponents => $value,
            $value instanceof UrlKitBuilder => $value->toComponents(),
            default => (string) $value,
        };
    }

    private static function componentsOrCurrent(string|Stringable|null $url): ?URLComponents
    {
        $url ??= self::full();

        return $url === null ? null : self::parseOrFail($url);
    }

    private static function originOf(URLComponents $components): ?string
    {
        try {
            return $components->origin()?->toString();
        } catch (URLException) {
            return null;
        }
    }

    /**
     * The application root with a trailing slash, so relative references resolve under its base
     * path ("docs" against "https://example.com/app" gives "https://example.com/app/docs").
     */
    private static function rootDirectory(): ?string
    {
        $root = self::root();

        return $root === null ? null : $root . '/';
    }

    /**
     * @throws URLException
     */
    private static function requireRoot(): string
    {
        return self::services()->requireRoot();
    }
}
