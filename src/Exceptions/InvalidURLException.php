<?php

declare(strict_types=1);

namespace Himelali\URLKit\Exceptions;

/**
 * Thrown when a URL, or one of its components, is syntactically invalid.
 */
class InvalidURLException extends URLException
{
    public static function forInput(string $url, string $reason): self
    {
        return new self(sprintf('Invalid URL "%s": %s.', self::printable($url), $reason));
    }

    public static function forComponent(string $component, string $value, string $reason): self
    {
        return new self(sprintf('Invalid URL %s "%s": %s.', $component, self::printable($value), $reason));
    }

    /**
     * Escapes control characters so exception messages cannot be used for log injection.
     */
    protected static function printable(string $value): string
    {
        return self::redact($value);
    }
}
