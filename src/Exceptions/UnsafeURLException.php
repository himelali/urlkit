<?php

declare(strict_types=1);

namespace Himelali\URLKit\Exceptions;

use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Security\Violation;

/**
 * Thrown when a syntactically valid URL is rejected by a security policy.
 */
class UnsafeURLException extends URLException
{
    /**
     * @var list<Violation>
     */
    private array $violations = [];

    public static function because(string $url, string $reason): self
    {
        return new self(sprintf('Unsafe URL "%s": %s.', self::printable($url), $reason));
    }

    public static function fromResult(SecurityResult $result): self
    {
        $exception = self::because($result->url(), implode('; ', $result->reasons()));
        $exception->violations = $result->violations();

        return $exception;
    }

    /**
     * @return list<Violation>
     */
    public function violations(): array
    {
        return $this->violations;
    }

    private static function printable(string $url): string
    {
        return self::redact($url);
    }
}
