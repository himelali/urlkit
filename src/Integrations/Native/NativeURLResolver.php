<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Native;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\URLComponents;

/**
 * Resolves request URLs from PHP server variables ($_SERVER) without any framework.
 *
 * Security
 *  - The Host header is client-controlled. It is validated as a hostname or IP address (with an
 *    optional port); anything else makes the resolver return null instead of a poisoned URL.
 *  - Configure $root in production: its scheme, host and port are then always used, and the Host
 *    header is never trusted. This prevents host-header injection in generated links.
 *  - X-Forwarded-Proto/Host/Port are ignored unless $trustForwardedHeaders is true. Enable it only
 *    behind a proxy that overwrites these headers on every request.
 *
 * No server variable is assumed to exist. In a CLI process without HTTP_HOST/SERVER_NAME every
 * method returns null (root() still returns the configured root, if any).
 */
final class NativeURLResolver implements URLResolverInterface
{
    private readonly ?URLComponents $root;

    private readonly Encoder $encoder;

    /**
     * @param array<array-key, mixed>|null $server                Server variables; null reads $_SERVER on each call
     * @param string|null                  $root                  Absolute http(s) application root, e.g.
     *                                                            "https://example.com/app"
     * @param bool                         $trustForwardedHeaders Honor X-Forwarded-* headers (trusted proxy only)
     *
     * @throws InvalidURLException when $root is not an absolute http(s) URL with a host
     */
    public function __construct(
        private readonly ?array $server = null,
        ?string $root = null,
        private readonly bool $trustForwardedHeaders = false,
    ) {
        $this->encoder = new Encoder();
        $this->root = $root === null ? null : self::parseRoot($root);
    }

    public function current(): ?string
    {
        return $this->request()?->withoutQuery()->toString();
    }

    public function full(): ?string
    {
        return $this->request()?->toString();
    }

    /**
     * The Referer header when it is a valid absolute http(s) URL; null otherwise.
     * The Referer is client-controlled: never redirect to it without validating it.
     */
    public function previous(): ?string
    {
        return self::webURL(self::string($this->server(), 'HTTP_REFERER'));
    }

    /**
     * The value when it is a valid absolute http(s) URL with a host, otherwise null.
     * Shared by the framework resolvers for client-controlled values such as the Referer.
     *
     * @internal
     */
    public static function webURL(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $url = URLComponents::fromString($value);
        } catch (InvalidURLException) {
            return null;
        }

        $scheme = strtolower((string) $url->scheme());

        $isWeb = ($scheme === 'http' || $scheme === 'https') && $url->host() !== null && $url->host() !== '';

        return $isWeb ? $url->toString() : null;
    }

    public function root(): ?string
    {
        if ($this->root !== null) {
            return $this->root->toString();
        }

        $server = $this->server();
        $origin = $this->requestOrigin($server);
        if ($origin === null) {
            return null;
        }

        return rtrim($origin->withPath($this->basePath($server))->toString(), '/');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function server(): array
    {
        return $this->server ?? $_SERVER;
    }

    private function request(): ?URLComponents
    {
        $server = $this->server();
        $origin = $this->root?->withPath('')->withoutQuery()->withoutFragment() ?? $this->requestOrigin($server);
        if ($origin === null) {
            return null;
        }

        [$path, $query] = $this->requestTarget($server);

        try {
            return $origin->withPath($path)->withQuery($query);
        } catch (InvalidURLException) {
            return null;
        }
    }

    /**
     * Path and query of the request target. Absolute-form targets ("GET http://host/path") are
     * reduced to their path and query; the host always comes from the validated origin.
     *
     * @param array<array-key, mixed> $server
     *
     * @return array{0: string, 1: ?string}
     */
    private function requestTarget(array $server): array
    {
        $target = self::string($server, 'REQUEST_URI') ?? '/';

        if (preg_match('~^[A-Za-z][A-Za-z0-9+.\-]*://[^/?#]*~', $target, $m) === 1) {
            $target = substr($target, strlen($m[0]));
        }

        $target = explode('#', $target, 2)[0];
        [$path, $query] = array_pad(explode('?', $target, 2), 2, null);

        $path = $this->encoder->encodePath($path === null || $path === '' ? '/' : $path);
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        return [$path, $query === null ? null : $this->encoder->encodeQuery($query)];
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private function requestOrigin(array $server): ?URLComponents
    {
        $scheme = $this->isSecure($server) ? 'https' : 'http';

        $hostHeader = ($this->trustForwardedHeaders ? self::firstValue(
            self::string($server, 'HTTP_X_FORWARDED_HOST'),
        ) : null)
            ?? self::string($server, 'HTTP_HOST');

        $port = null;
        if ($hostHeader !== null) {
            $parsed = self::splitHostPort($hostHeader);
            if ($parsed === null) {
                return null;
            }
            [$host, $port] = $parsed;
        } else {
            $host = self::string($server, 'SERVER_NAME');
            if ($host === null || Domain::tryFrom($host) === null) {
                return null;
            }
            $host = self::bracketIPv6($host);
            $port = self::port(self::string($server, 'SERVER_PORT'));
        }

        if ($this->trustForwardedHeaders) {
            $port = self::port(self::firstValue(self::string($server, 'HTTP_X_FORWARDED_PORT'))) ?? $port;
        }

        if ($port === ($scheme === 'https' ? 443 : 80)) {
            $port = null;
        }

        try {
            return new URLComponents(scheme: $scheme, host: $host, port: $port);
        } catch (InvalidURLException) {
            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private function isSecure(array $server): bool
    {
        if ($this->trustForwardedHeaders) {
            $proto = self::firstValue(self::string($server, 'HTTP_X_FORWARDED_PROTO'));
            if ($proto !== null) {
                return strtolower($proto) === 'https';
            }
        }

        $https = self::string($server, 'HTTPS');
        if ($https !== null && strtolower($https) !== 'off') {
            return true;
        }

        return strtolower(self::string($server, 'REQUEST_SCHEME') ?? '') === 'https'
            || self::string($server, 'SERVER_PORT') === '443';
    }

    /**
     * The directory (or front controller) the application is served from, e.g. "/app/public".
     *
     * @param array<array-key, mixed> $server
     */
    private function basePath(array $server): string
    {
        $script = self::string($server, 'SCRIPT_NAME');
        if ($script === null || $script[0] !== '/') {
            return '';
        }

        $path = $this->requestTarget($server)[0];
        $requestPath = rawurldecode($path);

        if ($requestPath === $script || str_starts_with($requestPath, $script . '/')) {
            return $this->encoder->encodePath($script);
        }

        $directory = str_replace('\\', '/', dirname($script));
        if ($directory === '/' || $directory === '.' || $directory === '') {
            return '';
        }

        return $requestPath === $directory || str_starts_with($requestPath, $directory . '/')
            ? $this->encoder->encodePath($directory)
            : '';
    }

    /**
     * Splits and validates "host[:port]" from a Host header.
     *
     * @return array{0: string, 1: ?int}|null
     */
    private static function splitHostPort(string $value): ?array
    {
        if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[^:\[\]]+)(?::(\d{1,5}))?$/D', $value, $m) !== 1) {
            return null;
        }

        if (Domain::tryFrom($m[1]) === null) {
            return null;
        }

        $port = isset($m[2]) ? self::port($m[2]) : null;
        if (isset($m[2]) && $port === null) {
            return null;
        }

        return [$m[1], $port];
    }

    private static function bracketIPv6(string $host): string
    {
        return str_contains($host, ':') && $host[0] !== '[' ? '[' . $host . ']' : $host;
    }

    private static function port(?string $value): ?int
    {
        if ($value === null || preg_match('/^\d{1,5}$/D', $value) !== 1 || (int) $value > 65535) {
            return null;
        }

        return (int) $value;
    }

    /**
     * First entry of a comma-separated proxy header ("https, http" gives "https").
     */
    private static function firstValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $first = trim(explode(',', $value, 2)[0]);

        return $first === '' ? null : $first;
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private static function string(array $server, string $key): ?string
    {
        $value = $server[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function parseRoot(string $root): URLComponents
    {
        $url = URLComponents::fromString($root);
        $scheme = strtolower((string) $url->scheme());

        if (
            ($scheme !== 'http' && $scheme !== 'https') || $url->host() === null || $url->host() === ''
            || $url->hasQuery() || $url->hasFragment() || $url->hasCredentials()
        ) {
            throw InvalidURLException::forInput(
                $root,
                'the root must be an absolute http(s) URL without credentials, query or fragment',
            );
        }

        return $url->withPath(rtrim($url->path(), '/'));
    }
}
