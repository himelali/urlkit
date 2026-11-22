<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Support\Syntax;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Strict RFC 3986 URL parser.
 *
 * The string is split with the RFC 3986 Appendix B expression, the authority is split into
 * userinfo, host and port, and every component is then validated by URLComponents.
 *
 * Accepted: absolute URLs, relative references ("/path", "path", "?q", "#f"), protocol-relative
 * URLs ("//host/path"), IPv4 and bracketed IPv6 hosts, credentials, Unicode (IRI) characters.
 *
 * Rejected (InvalidURLException):
 *  - ASCII whitespace or control characters anywhere (including CR/LF);
 *  - malformed percent-escapes ("%zz", a trailing "%");
 *  - characters that must be encoded ("<", ">", "\", "^", "`", "{", "|", "}", '"');
 *  - invalid schemes, non-numeric or out-of-range ports, malformed IPv6 literals;
 *  - http, https, ws, wss and ftp URLs without a host ("http:///path", "https:example.com").
 *
 * Strings without a scheme are parsed as relative references, exactly as the RFC prescribes:
 * "example.com/path" is a path, not a host. Nothing is guessed or repaired.
 */
final class Parser
{
    private const PATTERN = '~^(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~sD';

    /**
     * @throws InvalidURLException
     */
    public function parse(string|Stringable $url): URLComponents
    {
        $url = (string) $url;

        if (Syntax::hasControlOrWhitespace($url)) {
            throw InvalidURLException::forInput($url, 'it contains whitespace or control characters');
        }

        if (preg_match(self::PATTERN, $url, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw InvalidURLException::forInput($url, 'it could not be parsed');
        }

        [, $scheme, $authority, $path, $query, $fragment] = $m + [null, null, null, null, null, null];

        $user = $pass = $host = $port = null;
        if ($authority !== null) {
            [$user, $pass, $host, $port] = $this->parseAuthority($url, $authority);
        }

        $components = new URLComponents(
            scheme: $scheme,
            host: $host,
            port: $port,
            path: $path,
            query: $query,
            fragment: $fragment,
            user: $user,
            pass: $pass,
        );

        if ($scheme !== null && Syntax::requiresHost($scheme) && ($host === null || $host === '')) {
            throw InvalidURLException::forInput($url, sprintf('a "%s" URL requires a host', strtolower($scheme)));
        }

        return $components;
    }

    /**
     * Parses the URL, returning null instead of throwing when it is invalid.
     */
    public function tryParse(string|Stringable $url): ?URLComponents
    {
        try {
            return $this->parse($url);
        } catch (InvalidURLException) {
            return null;
        }
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: string, 3: ?int}
     */
    private function parseAuthority(string $url, string $authority): array
    {
        $user = $pass = null;

        $at = strrpos($authority, '@');
        if ($at !== false) {
            $userInfo = substr($authority, 0, $at);
            $authority = substr($authority, $at + 1);

            $colon = strpos($userInfo, ':');
            if ($colon === false) {
                $user = $userInfo;
            } else {
                $user = substr($userInfo, 0, $colon);
                $pass = substr($userInfo, $colon + 1);
            }
        }

        if ($authority !== '' && $authority[0] === '[') {
            $end = strpos($authority, ']');
            if ($end === false) {
                throw InvalidURLException::forInput($url, 'the IPv6 address is missing its closing "]"');
            }

            $host = substr($authority, 0, $end + 1);
            $rest = substr($authority, $end + 1);
            if ($rest !== '' && $rest[0] !== ':') {
                throw InvalidURLException::forInput($url, 'unexpected characters after the IPv6 address');
            }
            $portString = $rest === '' ? null : substr($rest, 1);
        } else {
            $colon = strrpos($authority, ':');
            $host = $colon === false ? $authority : substr($authority, 0, $colon);
            $portString = $colon === false ? null : substr($authority, $colon + 1);
        }

        return [$user, $pass, $host, $this->parsePort($url, $portString)];
    }

    /**
     * An empty port ("example.com:") is allowed by RFC 3986 and treated as no port.
     */
    private function parsePort(string $url, ?string $port): ?int
    {
        if ($port === null || $port === '') {
            return null;
        }

        if (preg_match('/^\d+$/D', $port) !== 1) {
            throw InvalidURLException::forInput($url, sprintf('the port "%s" is not numeric', $port));
        }

        if (strlen(ltrim($port, '0')) > 5 || (int) $port > 65535) {
            throw InvalidURLException::forInput($url, sprintf('the port "%s" is out of range (0-65535)', $port));
        }

        return (int) $port;
    }
}
