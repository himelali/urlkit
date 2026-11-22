<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Support\Syntax;

/**
 * Component-aware percent-encoding.
 *
 * The component encoders (encodePath(), encodeSegment(), encodeQuery(), encodeFragment(), encodeUserInfo())
 * only encode characters that are not allowed in that component, and never double-encode an existing,
 * valid percent-escape. Running them repeatedly is therefore idempotent.
 *
 * encode()/decode() and rawEncode()/rawDecode() are thin, explicit wrappers around PHP's
 * urlencode()/urldecode() (form encoding, "+" for space) and rawurlencode()/rawurldecode() (RFC 3986).
 */
final class Encoder
{
    /**
     * application/x-www-form-urlencoded encoding (space becomes "+").
     */
    public function encode(string $value): string
    {
        return urlencode($value);
    }

    /**
     * application/x-www-form-urlencoded decoding ("+" becomes a space).
     */
    public function decode(string $value): string
    {
        return urldecode($value);
    }

    /**
     * RFC 3986 encoding of every character except unreserved ones (space becomes "%20").
     */
    public function rawEncode(string $value): string
    {
        return rawurlencode($value);
    }

    /**
     * RFC 3986 decoding ("+" stays a literal plus sign).
     */
    public function rawDecode(string $value): string
    {
        return rawurldecode($value);
    }

    /**
     * Encodes characters that are not allowed in a path. "/" is kept as a separator.
     */
    public function encodePath(string $path): string
    {
        return $this->encodeExcept($path, Syntax::SUB_DELIMS . Syntax::PCHAR_EXTRA . '/');
    }

    /**
     * Decodes a path for display. Encoded slashes (%2F) are kept encoded, because decoding them
     * would change the path structure.
     */
    public function decodePath(string $path): string
    {
        $parts = preg_split('/(%2F)/i', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$path];
        $decoded = '';
        foreach ($parts as $index => $part) {
            $decoded .= $index % 2 === 1 ? $part : rawurldecode($part);
        }

        return $decoded;
    }

    /**
     * Encodes a single path segment; "/" is encoded so it cannot introduce a new segment.
     */
    public function encodeSegment(string $segment): string
    {
        return $this->encodeExcept($segment, Syntax::SUB_DELIMS . Syntax::PCHAR_EXTRA);
    }

    public function decodeSegment(string $segment): string
    {
        return rawurldecode($segment);
    }

    /**
     * Encodes characters that are not allowed in a whole query string. "&" and "=" are preserved.
     */
    public function encodeQuery(string $query): string
    {
        return $this->encodeExcept($query, Syntax::SUB_DELIMS . Syntax::PCHAR_EXTRA . Syntax::QUERY_EXTRA);
    }

    /**
     * Decodes a query key or value the way PHP's $_GET does ("+" becomes a space).
     */
    public function decodeQuery(string $query): string
    {
        return urldecode($query);
    }

    /**
     * Encodes a single query key or value. Everything except unreserved characters is encoded,
     * so "&", "=", "+" and "#" inside values can never change the query structure.
     */
    public function encodeQueryComponent(string $value): string
    {
        return rawurlencode($value);
    }

    public function encodeFragment(string $fragment): string
    {
        return $this->encodeExcept($fragment, Syntax::SUB_DELIMS . Syntax::PCHAR_EXTRA . Syntax::QUERY_EXTRA);
    }

    public function decodeFragment(string $fragment): string
    {
        return rawurldecode($fragment);
    }

    /**
     * Encodes a plain username or password for use in the userinfo component.
     * ":" is encoded in usernames (it separates the password) but kept in passwords.
     */
    public function encodeUserInfo(string $value, bool $isPassword = false): string
    {
        return $this->encodeExcept($value, Syntax::SUB_DELIMS . ($isPassword ? ':' : ''));
    }

    /**
     * RFC 3986 section 6.2.2 normalization of percent-encoding:
     * hex digits are uppercased and escapes of unreserved characters are decoded.
     */
    public function normalizeEncoding(string $value): string
    {
        return preg_replace_callback(
            '/%([0-9A-Fa-f]{2})/',
            static function (array $m): string {
                $char = chr((int) hexdec($m[1]));

                return str_contains(Syntax::UNRESERVED, $char) ? $char : '%' . strtoupper($m[1]);
            },
            $value,
        ) ?? $value;
    }

    /**
     * Percent-encodes every byte that is neither unreserved, in $allowed, nor part of a valid escape.
     */
    private function encodeExcept(string $value, string $allowed): string
    {
        $class = preg_quote(Syntax::UNRESERVED . $allowed, '/');

        return preg_replace_callback(
            '/[^' . $class . '%]|%(?![0-9A-Fa-f]{2})/',
            static fn (array $m): string => rawurlencode($m[0]),
            $value,
        ) ?? $value;
    }
}
