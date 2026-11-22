<?php

declare(strict_types=1);

namespace Himelali\URLKit\Exceptions;

use RuntimeException;

/**
 * Base exception for every error raised by Himelali URLKit.
 *
 * Catch this type to handle any URLKit failure in one place.
 */
class URLException extends RuntimeException
{
    public static function missingExtension(string $extension, string $feature): self
    {
        return new self(sprintf('The PHP "%s" extension is required for %s.', $extension, $feature));
    }

    public static function invalidArgument(string $message): self
    {
        return new self($message);
    }

    /**
     * Makes a URL safe to put in an exception message (and therefore in logs): the whole userinfo
     * is masked ("https://token@host" and "https://user:pass@host" become "https://***@host"), also
     * for strings that could not be parsed; C0/C1 controls, DEL and the Unicode line separators are
     * escaped; the result is truncated to 200 bytes.
     */
    protected static function redact(string $value): string
    {
        $masked = preg_replace('~^((?:[A-Za-z][A-Za-z0-9+.\-]*:)?//)[^/?#]*@~', '$1***@', $value) ?? '';

        $escaped = preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/',
            static fn (array $m): string => implode(
                '',
                array_map(static fn (string $byte): string => sprintf('\x%02X', ord($byte)), str_split($m[0])),
            ),
            $masked,
        ) ?? '';

        return strlen($escaped) > 200 ? substr($escaped, 0, 200) . '...' : $escaped;
    }
}
