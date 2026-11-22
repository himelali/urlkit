<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLPath;
use Himelali\URLKit\ValueObjects\URLQuery;
use Stringable;

/**
 * Creates URLs and combines references.
 *
 *  - build():    assemble a URL from plain (unencoded) parts;
 *  - resolve():  RFC 3986 section 5.2 reference resolution, exactly as browsers resolve links;
 *  - join():     append path parts to a base URL's path (not RFC resolution);
 *  - relative(): the shortest reference that resolve() turns back into the target.
 */
final class Builder
{
    private const BUILD_KEYS = [
        'scheme',
        'user',
        'username',
        'pass',
        'password',
        'host',
        'port',
        'path',
        'query',
        'fragment',
    ];

    public function __construct(private readonly Encoder $encoder = new Encoder())
    {
    }

    /**
     * Assembles a URL from plain parts. Values are percent-encoded where needed (existing valid
     * escapes are kept), so both "my file" and "my%20file" give "my%20file".
     *
     * Keys: scheme, user|username, pass|password, host, port (int or numeric string),
     * path (string, or list of segments), query (string or parameter array), fragment.
     *
     * @param array<string, mixed> $parts
     *
     * @throws InvalidURLException
     * @throws URLException for unknown keys or unsupported value types
     */
    public function build(array $parts): URLComponents
    {
        $unknown = array_diff(array_keys($parts), self::BUILD_KEYS);
        if ($unknown !== []) {
            throw URLException::invalidArgument(sprintf(
                'Unknown URL part(s): %s. Supported: %s.',
                implode(', ', $unknown),
                implode(', ', self::BUILD_KEYS),
            ));
        }

        $user = self::stringPart($parts, 'user') ?? self::stringPart($parts, 'username');
        $pass = self::stringPart($parts, 'pass') ?? self::stringPart($parts, 'password');
        $fragment = self::stringPart($parts, 'fragment');

        return new URLComponents(
            scheme: self::stringPart($parts, 'scheme'),
            host: self::stringPart($parts, 'host'),
            port: self::portPart($parts['port'] ?? null),
            path: $this->pathPart($parts['path'] ?? '', isset($parts['host'])),
            query: $this->queryPart($parts['query'] ?? null),
            fragment: $fragment === null ? null : $this->encoder->encodeFragment($fragment),
            user: $user === null ? null : $this->encoder->encodeUserInfo($user),
            pass: $pass === null ? null : $this->encoder->encodeUserInfo($pass, true),
        );
    }

    public function withScheme(string|Stringable|URLComponents $url, ?string $scheme): URLComponents
    {
        return URLComponents::from($url)->withScheme($scheme);
    }

    /**
     * Sets the host (Unicode hosts are kept as given). Null removes the whole authority.
     */
    public function withHost(string|Stringable|URLComponents $url, ?string $host): URLComponents
    {
        return URLComponents::from($url)->withHost($host);
    }

    public function withPort(string|Stringable|URLComponents $url, ?int $port): URLComponents
    {
        return URLComponents::from($url)->withPort($port);
    }

    /**
     * Sets the path from plain text; characters not allowed in a path are encoded.
     */
    public function withPath(string|Stringable|URLComponents $url, string $path): URLComponents
    {
        return URLComponents::from($url)->withPath($this->encoder->encodePath($path));
    }

    /**
     * Replaces the query: a parameter array, a query string (a leading "?" is ignored, characters
     * not allowed are encoded), or null to remove it. An empty array removes the query.
     *
     * @param string|array<array-key, mixed>|null $query
     */
    public function withQuery(string|Stringable|URLComponents $url, string|array|null $query): URLComponents
    {
        return URLComponents::from($url)->withQuery($this->queryPart($query));
    }

    /**
     * Sets the fragment from plain text (a leading "#" is ignored). Null removes it.
     */
    public function withFragment(string|Stringable|URLComponents $url, ?string $fragment): URLComponents
    {
        if ($fragment !== null && str_starts_with($fragment, '#')) {
            $fragment = substr($fragment, 1);
        }

        return URLComponents::from($url)->withFragment(
            $fragment === null ? null : $this->encoder->encodeFragment($fragment),
        );
    }

    /**
     * Sets plain-text credentials (encoded as needed). A null username removes them.
     */
    public function withCredentials(
        string|Stringable|URLComponents $url,
        ?string $username,
        ?string $password = null,
    ): URLComponents {
        return URLComponents::from($url)->withUserInfo(
            $username === null ? null : $this->encoder->encodeUserInfo($username),
            $username === null || $password === null ? null : $this->encoder->encodeUserInfo($password, true),
        );
    }

    /**
     * A URL for a path under $base, keeping the base path (Laravel's url()->to() semantics):
     * to('https://example.com/app', '/users') gives "https://example.com/app/users".
     * Absolute URLs are returned as they are; protocol-relative ones take the base scheme.
     * The reference's query and fragment are kept; $query parameters are set on top.
     *
     * @param array<array-key, mixed> $query
     * @param bool|null               $secure Force https (true) or http (false)
     *
     * @throws URLException when the reference is relative and no base is given
     */
    public function to(
        string|Stringable|URLComponents|null $base,
        string|Stringable|URLComponents $reference,
        array $query = [],
        ?bool $secure = null,
    ): URLComponents {
        $reference = URLComponents::from($reference);

        if ($reference->isAbsolute()) {
            $url = $reference;
        } else {
            if ($base === null) {
                throw new URLException(sprintf(
                    'A base URL is required to build "%s". Configure an application root'
                    . ' (e.g. NativeURLResolver(root: "https://example.com")) or pass one.',
                    $reference->toString(),
                ));
            }

            $url = $reference->host() !== null
                ? $this->resolve($base, $reference)
                : $this->join(
                    $base,
                    $reference->path(),
                )->withQuery($reference->query())->withFragment($reference->fragment());
        }

        if ($query !== []) {
            $url = $url->withQuery($url->toQuery()->set($query));
        }

        return $secure === null ? $url : $url->withScheme($secure ? 'https' : 'http');
    }

    /**
     * Resolves a reference against an absolute base URL (RFC 3986 section 5.2.2).
     *
     * @throws InvalidURLException when either value is invalid or the base has no scheme
     */
    public function resolve(
        string|Stringable|URLComponents $base,
        string|Stringable|URLComponents $reference,
    ): URLComponents {
        $base = URLComponents::from($base);
        $reference = URLComponents::from($reference);

        if ($reference->scheme() !== null) {
            return $reference->withPath(self::removeDotSegments($reference->path()));
        }

        if ($base->scheme() === null) {
            throw InvalidURLException::forInput(
                $base->toString(),
                'a base URL must be absolute (have a scheme) to resolve references',
            );
        }

        if ($reference->host() !== null) {
            return $reference->withScheme($base->scheme())->withPath(self::removeDotSegments($reference->path()));
        }

        if ($reference->path() === '') {
            $path = $base->path();
            $query = $reference->query() ?? $base->query();
        } else {
            $path = str_starts_with($reference->path(), '/')
                ? $reference->path()
                : self::merge($base, $reference->path());
            $path = self::removeDotSegments($path);
            $query = $reference->query();
        }

        return $base->withQuery($query)->withFragment($reference->fragment())->withPath($path);
    }

    /**
     * Appends path parts to the base URL's path with exactly one "/" between parts.
     * Query and fragment of the base are kept. Parts are encoded where needed.
     *
     * join('https://example.com/api', 'users', '42') gives "https://example.com/api/users/42".
     */
    public function join(string|Stringable|URLComponents $base, string|int ...$paths): URLComponents
    {
        $base = URLComponents::from($base);
        $path = $base->toPath();

        foreach ($paths as $part) {
            $path = $path->append((string) $part);
        }

        return $base->withPath($path->value());
    }

    /**
     * The shortest relative reference from $base to $target, such that resolve($base, result) equals
     * $target exactly (after dot-segment removal). Authorities are compared exactly; normalize both
     * URLs first if "https://EXAMPLE.com:443" and "https://example.com" should count as the same.
     *
     * Different schemes return the target unchanged; different authorities return a network-path
     * reference ("//host/path"). Relative targets are returned unchanged.
     */
    public function relative(
        string|Stringable|URLComponents $target,
        string|Stringable|URLComponents $base,
    ): URLComponents {
        $target = URLComponents::from($target);
        $base = URLComponents::from($base);

        // Exact comparison, like the authority, so the result resolves back to the target byte for byte.
        if ($target->scheme() === null || $base->scheme() === null || $target->scheme() !== $base->scheme()) {
            return $target;
        }

        // Without an authority the target cannot inherit none from a base that has one.
        if ($target->host() === null && $base->host() !== null) {
            return $target;
        }

        if (!self::sameAuthority($target, $base)) {
            return $target->withScheme(null);
        }

        $targetPath = self::removeDotSegments($target->path());

        if ($targetPath === '' && $target->host() !== null) {
            return $target->withScheme(null);
        }

        // Resolving an empty path keeps the base path as written (RFC 3986 5.2.2), so compare raw.
        if ($targetPath === $base->path() && $target->query() === $base->query()) {
            // "#frag", or the empty reference, which resolves to the base without its fragment.
            return new URLComponents(fragment: $target->fragment());
        }

        $basePath = self::removeDotSegments($base->path());
        $basePath = $basePath === '' && $base->host() !== null ? '/' : $basePath;

        // Dot segments in a path-relative reference only resolve predictably between absolute paths.
        if (!str_starts_with($basePath, '/') || !str_starts_with($targetPath, '/')) {
            return $target;
        }

        $path = self::relativePath($basePath, $targetPath);

        return new URLComponents(path: $path, query: $target->query(), fragment: $target->fragment());
    }

    /**
     * RFC 3986 section 5.2.4.
     */
    private static function removeDotSegments(string $path): string
    {
        return (new URLPath($path))->withoutDotSegments()->value();
    }

    /**
     * RFC 3986 section 5.2.3.
     */
    private static function merge(URLComponents $base, string $referencePath): string
    {
        if ($base->host() !== null && $base->path() === '') {
            return '/' . $referencePath;
        }

        $slash = strrpos($base->path(), '/');

        return ($slash === false ? '' : substr($base->path(), 0, $slash + 1)) . $referencePath;
    }

    /**
     * Exact comparison, so that resolving the result reproduces the target byte for byte.
     * Normalize both URLs first to treat "EXAMPLE.com:443" and "example.com" as the same.
     */
    private static function sameAuthority(URLComponents $a, URLComponents $b): bool
    {
        return $a->authority() === $b->authority();
    }

    private static function relativePath(string $basePath, string $targetPath): string
    {
        $baseDirectory = explode('/', $basePath);
        array_pop($baseDirectory); // drop the base "file" segment
        $targetSegments = explode('/', $targetPath);

        $common = 0;
        $max = min(count($baseDirectory), count($targetSegments) - 1);
        while ($common < $max && $baseDirectory[$common] === $targetSegments[$common]) {
            $common++;
        }

        $relative = str_repeat(
            '../',
            count($baseDirectory) - $common,
        ) . implode('/', array_slice($targetSegments, $common));

        if ($relative === '') {
            return './';
        }

        $first = explode('/', $relative, 2)[0];
        if (str_starts_with($relative, '/') || str_contains($first, ':')) {
            return './' . $relative;
        }

        return $relative;
    }

    /**
     * @param array<string, mixed> $parts
     */
    private static function stringPart(array $parts, string $key): ?string
    {
        $value = $parts[$key] ?? null;

        return match (true) {
            $value === null, is_string($value) => $value,
            is_int($value), $value instanceof Stringable => (string) $value,
            default => throw URLException::invalidArgument(
                sprintf('URL part "%s" must be a string, %s given.', $key, get_debug_type($value)),
            ),
        };
    }

    private static function portPart(mixed $port): ?int
    {
        if ($port === null || is_int($port)) {
            return $port;
        }

        if (is_string($port) && preg_match('/^\d{1,5}$/D', $port) === 1) {
            return (int) $port;
        }

        throw URLException::invalidArgument(
            sprintf('URL part "port" must be an integer, %s given.', get_debug_type($port)),
        );
    }

    private function pathPart(mixed $path, bool $hasHost): string
    {
        if (is_array($path)) {
            $segments = [];
            foreach ($path as $segment) {
                if (!is_string($segment) && !is_int($segment)) {
                    throw URLException::invalidArgument(
                        sprintf('Path segments must be strings or integers, %s given.', get_debug_type($segment)),
                    );
                }
                $segments[] = $segment;
            }

            return URLPath::fromSegments($segments, $hasHost || $segments === [])->value();
        }

        if (!is_string($path)) {
            throw URLException::invalidArgument(
                sprintf('URL part "path" must be a string or a list of segments, %s given.', get_debug_type($path)),
            );
        }

        return $this->encoder->encodePath($path);
    }

    private function queryPart(mixed $query): ?string
    {
        if ($query === null) {
            return null;
        }

        if (is_array($query)) {
            $built = URLQuery::fromArray($query);

            return $built->isEmpty() ? null : $built->toString();
        }

        if (!is_string($query)) {
            throw URLException::invalidArgument(
                sprintf('URL part "query" must be a string or an array, %s given.', get_debug_type($query)),
            );
        }

        return $this->encoder->encodeQuery(str_starts_with($query, '?') ? substr($query, 1) : $query);
    }
}
