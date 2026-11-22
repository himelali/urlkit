<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Parser;
use Himelali\URLKit\Support\Syntax;
use JsonSerializable;
use Stringable;

/**
 * Immutable origin: scheme, host and effective port (RFC 6454).
 *
 * The scheme and host are normalized (lowercase, punycode for IDNs when ext-intl is available,
 * no trailing dot) and the port is the effective one, so "https://Example.com" and
 * "https://example.com:443" are the same origin. Credentials, path, query and fragment are ignored.
 */
final readonly class Origin implements Stringable, JsonSerializable
{
    private string $scheme;
    private string $host;
    private ?int $port;

    /**
     * @throws InvalidURLException
     */
    public function __construct(string $scheme, string $host, ?int $port = null)
    {
        if (!Syntax::isValidScheme($scheme)) {
            throw InvalidSchemeException::malformed($scheme);
        }

        if ($host === '' || !Syntax::isValidHost($host)) {
            throw InvalidURLException::forComponent('host', $host, 'an origin requires a valid, non-empty host');
        }

        if ($port !== null && !Syntax::isValidPort($port)) {
            throw InvalidURLException::forComponent('port', (string) $port, 'it must be between 0 and 65535');
        }

        $this->scheme = strtolower($scheme);
        $this->host = self::normalizeHost($host);
        $this->port = $port ?? Syntax::defaultPort($this->scheme);
    }

    /**
     * The origin of a URL, or null when it has no scheme or no host (relative, "mailto:", "file:///").
     */
    public static function fromComponents(URLComponents $components): ?self
    {
        $scheme = $components->scheme();
        $host = $components->host();

        if ($scheme === null || $host === null || $host === '') {
            return null;
        }

        return new self($scheme, $host, $components->port());
    }

    /**
     * @throws InvalidURLException when the URL cannot be parsed
     */
    public static function fromString(string|Stringable $url): ?self
    {
        return self::fromComponents((new Parser())->parse($url));
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function host(): string
    {
        return $this->host;
    }

    /**
     * The effective port: explicit, or the scheme default. Null for unknown schemes without a port.
     */
    public function port(): ?int
    {
        return $this->port;
    }

    public function isDefaultPort(): bool
    {
        return $this->port === Syntax::defaultPort($this->scheme);
    }

    public function equals(self $other): bool
    {
        return $this->scheme === $other->scheme
            && $this->host === $other->host
            && $this->port === $other->port;
    }

    /**
     * "scheme://host[:port]"; the port is omitted when it is the scheme default.
     */
    public function toString(): string
    {
        $port = $this->port === null || $this->isDefaultPort() ? '' : ':' . $this->port;

        return $this->scheme . '://' . $this->host . $port;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    private static function normalizeHost(string $host): string
    {
        $domain = Domain::tryFrom(rawurldecode($host));

        if ($domain === null) {
            return strtolower($host);
        }

        try {
            return $domain->normalized();
        } catch (URLException) {
            // Unicode host without ext-intl: only ASCII letters can be case-folded reliably.
            return strtolower(rtrim($domain->value(), '.'));
        }
    }
}
