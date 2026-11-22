<?php

declare(strict_types=1);

namespace Himelali\URLKit\Security;

use Himelali\URLKit\ValueObjects\URLComponents;

/**
 * Outcome of a security check: every violation found, and (for checkResolved()) the vetted
 * IP addresses the connection must be pinned to.
 */
final readonly class SecurityResult
{
    /**
     * @param list<Violation> $violations
     * @param list<string>    $resolvedAddresses
     */
    public function __construct(
        private string $url,
        private ?URLComponents $components,
        private array $violations,
        private array $resolvedAddresses = [],
    ) {
    }

    public function isSafe(): bool
    {
        return $this->violations === [];
    }

    /**
     * @return list<Violation>
     */
    public function violations(): array
    {
        return $this->violations;
    }

    public function has(Violation $violation): bool
    {
        return in_array($violation, $this->violations, true);
    }

    public function firstViolation(): ?Violation
    {
        return $this->violations[0] ?? null;
    }

    /**
     * Human-readable reasons, one per violation.
     *
     * @return list<string>
     */
    public function reasons(): array
    {
        return array_map(static fn (Violation $v): string => $v->message(), $this->violations);
    }

    /**
     * The checked input, exactly as given.
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * The parsed URL, or null when it could not be parsed.
     */
    public function components(): ?URLComponents
    {
        return $this->components;
    }

    /**
     * IP addresses the host resolved to (checkResolved() only). Connect ONLY to these addresses,
     * e.g. with CURLOPT_RESOLVE, otherwise a second DNS lookup can return a different address
     * (DNS rebinding).
     *
     * @return list<string>
     */
    public function resolvedAddresses(): array
    {
        return $this->resolvedAddresses;
    }

    /**
     * @return array{safe: bool, violations: list<string>, reasons: list<string>, resolved_addresses: list<string>}
     */
    public function toArray(): array
    {
        return [
            'safe' => $this->isSafe(),
            'violations' => array_map(static fn (Violation $v): string => $v->value, $this->violations),
            'reasons' => $this->reasons(),
            'resolved_addresses' => $this->resolvedAddresses,
        ];
    }
}
