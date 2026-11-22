<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

/**
 * RFC 3986 grammar rules shared by the parser, the value objects and the encoder.
 *
 * Every rule that decides whether a URL component is syntactically valid lives here,
 * so that parsing a string and building a URL from components accept exactly the same input.
 *
 * Deliberate, documented deviations from strict RFC 3986:
 *  - Non-ASCII UTF-8 is accepted in hosts, paths, queries and fragments (IRI support, RFC 3987),
 *    except C1 controls, bidi formatting characters, U+2028/U+2029 and U+FEFF.
 *  - "[" and "]" are accepted unencoded in queries and fragments, because PHP-style
 *    array parameters (`tags[]=a`) are ubiquitous.
 *
 * @internal
 */
final class Syntax
{
    /** Characters that never need encoding (RFC 3986 section 2.3). */
    public const UNRESERVED = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

    /** Sub-component delimiters (RFC 3986 section 2.2). */
    public const SUB_DELIMS = "!$&'()*+,;=";

    /** Extra characters a path segment may contain besides unreserved and sub-delims. */
    public const PCHAR_EXTRA = ':@';

    /** Extra characters a query or fragment may contain besides pchar. */
    public const QUERY_EXTRA = '/?[]';

    /**
     * Default ports for schemes with a well-known port.
     *
     * @var array<string, int>
     */
    public const DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
        'ws' => 80,
        'wss' => 443,
        'ftp' => 21,
    ];

    /**
     * Hierarchical schemes for which an empty or missing host is malformed.
     *
     * @var list<string>
     */
    public const HOST_REQUIRED_SCHEMES = ['http', 'https', 'ws', 'wss', 'ftp'];

    public static function isValidScheme(string $scheme): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/D', $scheme) === 1;
    }

    public static function defaultPort(?string $scheme): ?int
    {
        return $scheme === null ? null : (self::DEFAULT_PORTS[strtolower($scheme)] ?? null);
    }

    public static function requiresHost(?string $scheme): bool
    {
        return $scheme !== null && in_array(strtolower($scheme), self::HOST_REQUIRED_SCHEMES, true);
    }

    public static function isValidPort(int $port): bool
    {
        return $port >= 0 && $port <= 65535;
    }

    /**
     * Whether the string contains ASCII control characters or whitespace.
     *
     * These are never valid anywhere in a URL; rejecting them prevents CRLF/header injection.
     */
    public static function hasControlOrWhitespace(string $value): bool
    {
        return preg_match('/[\x00-\x20\x7F]/', $value) === 1;
    }

    /**
     * Username part of the userinfo (no ":" allowed).
     */
    public static function isValidUser(string $user): bool
    {
        return self::matches($user, self::SUB_DELIMS, false);
    }

    /**
     * Password part of the userinfo (":" allowed after the first separator).
     */
    public static function isValidPassword(string $password): bool
    {
        return self::matches($password, self::SUB_DELIMS . ':', false);
    }

    /**
     * A registered name (RFC 3986 reg-name), optionally containing UTF-8 for IDNs.
     * An empty string is a valid (empty) host, e.g. in "file:///etc/hosts".
     */
    public static function isValidRegName(string $host): bool
    {
        return self::matches($host, self::SUB_DELIMS, true);
    }

    /**
     * A bracketed IP literal such as "[::1]". IPvFuture and zone identifiers are not supported.
     */
    public static function isValidIpLiteral(string $host): bool
    {
        if (strlen($host) < 3 || $host[0] !== '[' || !str_ends_with($host, ']')) {
            return false;
        }

        return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /**
     * A host as it appears in an authority: either an IP literal or a reg-name.
     */
    public static function isValidHost(string $host): bool
    {
        if ($host !== '' && $host[0] === '[') {
            return self::isValidIpLiteral($host);
        }

        return self::isValidRegName($host);
    }

    public static function isValidPath(string $path): bool
    {
        return self::matches($path, self::SUB_DELIMS . self::PCHAR_EXTRA . '/', true);
    }

    public static function isValidQuery(string $query): bool
    {
        return self::matches($query, self::SUB_DELIMS . self::PCHAR_EXTRA . self::QUERY_EXTRA, true);
    }

    public static function isValidFragment(string $fragment): bool
    {
        return self::isValidQuery($fragment);
    }

    /**
     * Whether the value consists only of unreserved characters, the given extra characters,
     * valid percent-encoded octets and (optionally) valid UTF-8 non-ASCII characters.
     */
    private static function matches(string $value, string $extra, bool $allowNonAscii): bool
    {
        if ($value === '') {
            return true;
        }

        $class = preg_quote(self::UNRESERVED . $extra, '/') . ($allowNonAscii ? '\x80-\xFF' : '');

        // Two linear scans instead of one "(?:[class]|%XX)*" pattern: the alternation backtracks
        // per character and exhausts PCRE's limits on long input, making valid URLs look invalid.
        if (preg_match('/[^' . $class . '%]/', $value) !== 0 || preg_match('/%(?![0-9A-Fa-f]{2})/', $value) !== 0) {
            return false;
        }

        if (!$allowNonAscii || preg_match('/[\x80-\xFF]/', $value) !== 1) {
            return true;
        }

        // Valid UTF-8 only, and none of the characters RFC 3987 excludes from IRIs: C1 controls
        // (not ucschar), bidi formatting characters (section 4.1 "MUST NOT"), plus the line/paragraph
        // separators and BOM, which are invisible and break logs and scripts.
        return preg_match('//u', $value) === 1
            && preg_match(
                '/[\x{80}-\x{9F}\x{61C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
                $value,
            ) !== 1;
    }
}
