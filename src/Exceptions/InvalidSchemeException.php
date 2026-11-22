<?php

declare(strict_types=1);

namespace Himelali\URLKit\Exceptions;

/**
 * Thrown when a scheme is malformed or not permitted in the current context.
 */
class InvalidSchemeException extends InvalidURLException
{
    public static function malformed(string $scheme): self
    {
        return new self(sprintf(
            'Invalid URL scheme "%s": a scheme must start with a letter followed by letters, digits, "+", "-" or ".".',
            self::printable($scheme),
        ));
    }

    /**
     * @param list<string> $allowed
     */
    public static function notAllowed(string $scheme, array $allowed): self
    {
        return new self(sprintf(
            'The URL scheme "%s" is not allowed. Allowed schemes: %s.',
            self::printable($scheme),
            $allowed === [] ? '(none)' : implode(', ', $allowed),
        ));
    }
}
