<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use Himelali\URLKit\Contracts\URLInterface;
use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\Parser;
use Himelali\URLKit\Support\Syntax;
use Stringable;

/**
 * Immutable, validated representation of a URL or relative reference (RFC 3986).
 *
 * Components are stored exactly as given, i.e. percent-encoded; nothing is normalized implicitly.
 * The one exception is the port, stored as an integer: "example.com:080" serializes as
 * "example.com:80" and an empty port ("example.com:") as no port. Everything else round-trips exactly.
 * Null means "absent" and an empty string means "present but empty", so
 * "https://example.com/?#" and "https://example.com/" are distinct and both round-trip exactly.
 *
 * Every instance satisfies RFC 3986 structural rules:
 *  - credentials and port require a host;
 *  - with a host, the path is empty or starts with "/";
 *  - without a host, the path cannot start with "//";
 *  - a relative reference cannot have ":" in its first path segment.
 *
 * Scheme-specific requirements (e.g. "https" needs a host) are enforced by the Parser, not here,
 * so that a URL can be assembled step by step (withScheme() then withHost()).
 */
final readonly class URLComponents implements URLInterface
{
    /**
     * @throws InvalidURLException when a component is malformed or the combination is impossible
     */
    public function __construct(
        private ?string $scheme = null,
        private ?string $host = null,
        private ?int $port = null,
        private string $path = '',
        private ?string $query = null,
        private ?string $fragment = null,
        private ?string $user = null,
        private ?string $pass = null,
    ) {
        $this->assertValid();
    }

    /**
     * @throws InvalidURLException
     */
    public static function fromString(string|Stringable $url): self
    {
        return (new Parser())->parse($url);
    }

    /**
     * Returns the instance unchanged, or parses a string / Stringable.
     *
     * @throws InvalidURLException
     */
    public static function from(string|Stringable|self $url): self
    {
        return $url instanceof self ? $url : self::fromString($url);
    }

    /**
     * Builds components from an array using parse_url() keys:
     * scheme, user, pass, host, port, path, query, fragment.
     *
     * @param array<string, mixed> $parts
     *
     * @throws InvalidURLException
     */
    public static function fromArray(array $parts): self
    {
        $string = static function (string $key) use ($parts): ?string {
            $value = $parts[$key] ?? null;
            if ($value === null || is_string($value)) {
                return $value;
            }
            if (is_int($value) || $value instanceof Stringable) {
                return (string) $value;
            }

            throw InvalidURLException::forComponent($key, get_debug_type($value), 'expected a string or null');
        };

        $port = $parts['port'] ?? null;
        if (is_string($port) && preg_match('/^\d{1,5}$/D', $port) === 1) {
            $port = (int) $port;
        }
        if ($port !== null && !is_int($port)) {
            throw InvalidURLException::forComponent('port', get_debug_type($port), 'expected an integer or null');
        }

        return new self(
            scheme: $string('scheme'),
            host: $string('host'),
            port: $port,
            path: $string('path') ?? '',
            query: $string('query'),
            fragment: $string('fragment'),
            user: $string('user'),
            pass: $string('pass'),
        );
    }

    public function scheme(): ?string
    {
        return $this->scheme;
    }

    public function username(): ?string
    {
        return $this->user;
    }

    public function password(): ?string
    {
        return $this->pass;
    }

    /**
     * "user[:password]", or null without credentials.
     */
    public function userInfo(): ?string
    {
        if ($this->user === null) {
            return null;
        }

        return $this->pass === null ? $this->user : $this->user . ':' . $this->pass;
    }

    /**
     * The host as stored; IPv6 hosts include their brackets ("[::1]").
     */
    public function host(): ?string
    {
        return $this->host;
    }

    /**
     * The explicit port, or null when none is given (see effectivePort()).
     */
    public function port(): ?int
    {
        return $this->port;
    }

    /**
     * The explicit port, or the scheme's default port (80 for http, 443 for https, ...).
     */
    public function effectivePort(): ?int
    {
        return $this->port ?? Syntax::defaultPort($this->scheme);
    }

    public function authority(): ?string
    {
        if ($this->host === null) {
            return null;
        }

        $userInfo = $this->userInfo();

        return ($userInfo === null ? '' : $userInfo . '@')
            . $this->host
            . ($this->port === null ? '' : ':' . $this->port);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(): ?string
    {
        return $this->query;
    }

    public function fragment(): ?string
    {
        return $this->fragment;
    }

    public function hasScheme(): bool
    {
        return $this->scheme !== null;
    }

    public function hasAuthority(): bool
    {
        return $this->host !== null;
    }

    public function hasCredentials(): bool
    {
        return $this->user !== null;
    }

    public function hasPort(): bool
    {
        return $this->port !== null;
    }

    public function hasQuery(): bool
    {
        return $this->query !== null;
    }

    public function hasFragment(): bool
    {
        return $this->fragment !== null;
    }

    /**
     * An absolute URL has a scheme (RFC 3986 section 4.3).
     */
    public function isAbsolute(): bool
    {
        return $this->scheme !== null;
    }

    /**
     * A relative reference has no scheme (RFC 3986 section 4.2).
     */
    public function isRelative(): bool
    {
        return $this->scheme === null;
    }

    /**
     * "//example.com/path": an authority without a scheme.
     */
    public function isProtocolRelative(): bool
    {
        return $this->scheme === null && $this->host !== null;
    }

    public function toQuery(): URLQuery
    {
        return URLQuery::fromString($this->query);
    }

    public function toPath(): URLPath
    {
        return new URLPath($this->path);
    }

    /**
     * The host as a Domain, or null when there is no host or it is not a valid DNS hostname / IP address.
     */
    public function domain(): ?Domain
    {
        return $this->host === null || $this->host === '' ? null : Domain::tryFrom($this->host);
    }

    /**
     * The origin (scheme, host, effective port), or null for URLs without a scheme or host.
     */
    public function origin(): ?Origin
    {
        return Origin::fromComponents($this);
    }

    public function withScheme(?string $scheme): self
    {
        return new self(
            $scheme,
            $this->host,
            $this->port,
            $this->path,
            $this->query,
            $this->fragment,
            $this->user,
            $this->pass,
        );
    }

    /**
     * Setting the host to null removes the whole authority, including credentials and port.
     * When a host is set, a relative path is made absolute ("a/b" becomes "/a/b").
     */
    public function withHost(?string $host): self
    {
        if ($host === null) {
            return new self(
                $this->scheme,
                null,
                null,
                self::pathWithoutAuthority($this->scheme, $this->path),
                $this->query,
                $this->fragment,
            );
        }

        return new self(
            $this->scheme,
            $host,
            $this->port,
            self::pathForAuthority($this->path),
            $this->query,
            $this->fragment,
            $this->user,
            $this->pass,
        );
    }

    public function withPort(?int $port): self
    {
        return new self(
            $this->scheme,
            $this->host,
            $port,
            $this->path,
            $this->query,
            $this->fragment,
            $this->user,
            $this->pass,
        );
    }

    public function withoutPort(): self
    {
        return $this->withPort(null);
    }

    /**
     * The path is adjusted where RFC 3986 section 5.3 requires it to keep the URL unambiguous:
     *  - with a host, a relative path is made absolute ("a/b" becomes "/a/b");
     *  - without a host, "//x" becomes "/.//x" so it cannot be read as an authority;
     *  - in a relative reference, "a:b" becomes "./a:b" so it cannot be read as a scheme.
     * Each adjusted path identifies the same resource after dot-segment removal.
     */
    public function withPath(string $path): self
    {
        $path = $this->host === null ? self::pathWithoutAuthority($this->scheme, $path) : self::pathForAuthority($path);

        return new self(
            $this->scheme,
            $this->host,
            $this->port,
            $path,
            $this->query,
            $this->fragment,
            $this->user,
            $this->pass,
        );
    }

    /**
     * @param string|URLQuery|null $query Raw (percent-encoded) query string without the leading "?", or a URLQuery
     */
    public function withQuery(string|URLQuery|null $query): self
    {
        $query = $query instanceof URLQuery ? ($query->isEmpty() ? null : $query->toString()) : $query;

        return new self(
            $this->scheme,
            $this->host,
            $this->port,
            $this->path,
            $query,
            $this->fragment,
            $this->user,
            $this->pass,
        );
    }

    public function withoutQuery(): self
    {
        return $this->withQuery(null);
    }

    public function withFragment(?string $fragment): self
    {
        return new self(
            $this->scheme,
            $this->host,
            $this->port,
            $this->path,
            $this->query,
            $fragment,
            $this->user,
            $this->pass,
        );
    }

    public function withoutFragment(): self
    {
        return $this->withFragment(null);
    }

    /**
     * @param string|null $user     Raw (percent-encoded) username; null removes the credentials
     * @param string|null $password Raw (percent-encoded) password
     */
    public function withUserInfo(?string $user, ?string $password = null): self
    {
        return new self(
            $this->scheme,
            $this->host,
            $this->port,
            $this->path,
            $this->query,
            $this->fragment,
            $user,
            $user === null ? null : $password,
        );
    }

    public function withoutCredentials(): self
    {
        return $this->withUserInfo(null);
    }

    /**
     * Exact, component-by-component equality (no normalization).
     */
    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * Components keyed like parse_url(). Absent components are null.
     *
     * @return array{
     *     scheme: ?string,
     *     user: ?string,
     *     pass: ?string,
     *     host: ?string,
     *     port: ?int,
     *     path: string,
     *     query: ?string,
     *     fragment: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'scheme' => $this->scheme,
            'user' => $this->user,
            'pass' => $this->pass,
            'host' => $this->host,
            'port' => $this->port,
            'path' => $this->path,
            'query' => $this->query,
            'fragment' => $this->fragment,
        ];
    }

    /**
     * Recomposes the URL (RFC 3986 section 5.3).
     */
    public function toString(): string
    {
        $authority = $this->authority();

        return ($this->scheme === null ? '' : $this->scheme . ':')
            . ($authority === null ? '' : '//' . $authority)
            . $this->path
            . ($this->query === null ? '' : '?' . $this->query)
            . ($this->fragment === null ? '' : '#' . $this->fragment);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    private static function pathForAuthority(string $path): string
    {
        return $path === '' || $path[0] === '/' ? $path : '/' . $path;
    }

    private static function pathWithoutAuthority(?string $scheme, string $path): string
    {
        if (str_starts_with($path, '//')) {
            return '/.' . $path;
        }

        if ($scheme === null && str_contains(explode('/', $path, 2)[0], ':')) {
            return './' . $path;
        }

        return $path;
    }

    private function assertValid(): void
    {
        if ($this->scheme !== null && !Syntax::isValidScheme($this->scheme)) {
            throw InvalidSchemeException::malformed($this->scheme);
        }

        if ($this->host !== null && !Syntax::isValidHost($this->host)) {
            throw InvalidURLException::forComponent('host', $this->host, 'it is not a valid host name or IP literal');
        }

        if ($this->port !== null) {
            if ($this->host === null) {
                throw InvalidURLException::forComponent('port', (string) $this->port, 'a port requires a host');
            }
            if (!Syntax::isValidPort($this->port)) {
                throw InvalidURLException::forComponent('port', (string) $this->port, 'it must be between 0 and 65535');
            }
        }

        if ($this->user !== null) {
            if ($this->host === null) {
                throw InvalidURLException::forComponent('username', '***', 'credentials require a host');
            }
            if (!Syntax::isValidUser($this->user)) {
                throw InvalidURLException::forComponent(
                    'username',
                    '***',
                    'it contains characters that must be percent-encoded',
                );
            }
        }

        if ($this->pass !== null) {
            if ($this->user === null) {
                throw InvalidURLException::forComponent('password', '***', 'a password requires a username');
            }
            if (!Syntax::isValidPassword($this->pass)) {
                throw InvalidURLException::forComponent(
                    'password',
                    '***',
                    'it contains characters that must be percent-encoded',
                );
            }
        }

        if (!Syntax::isValidPath($this->path)) {
            throw InvalidURLException::forComponent(
                'path',
                $this->path,
                'it contains characters that must be percent-encoded',
            );
        }

        if ($this->host !== null && $this->path !== '' && $this->path[0] !== '/') {
            throw InvalidURLException::forComponent(
                'path',
                $this->path,
                'with a host, the path must be empty or start with "/"',
            );
        }

        if ($this->host === null && str_starts_with($this->path, '//')) {
            throw InvalidURLException::forComponent(
                'path',
                $this->path,
                'without a host, the path cannot start with "//"',
            );
        }

        if ($this->scheme === null && $this->host === null && str_contains(explode('/', $this->path, 2)[0], ':')) {
            throw InvalidURLException::forComponent(
                'path',
                $this->path,
                'the first segment of a relative path cannot contain ":"',
            );
        }

        if ($this->query !== null && !Syntax::isValidQuery($this->query)) {
            throw InvalidURLException::forComponent(
                'query',
                $this->query,
                'it contains characters that must be percent-encoded',
            );
        }

        if ($this->fragment !== null && !Syntax::isValidFragment($this->fragment)) {
            throw InvalidURLException::forComponent(
                'fragment',
                $this->fragment,
                'it contains characters that must be percent-encoded',
            );
        }
    }
}
