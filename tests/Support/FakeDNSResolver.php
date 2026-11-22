<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Support;

use Himelali\URLKit\Contracts\DNSResolverInterface;

/**
 * Deterministic DNS for tests. Records every lookup so tests can prove when DNS is (not) used.
 * A list of answers per host simulates DNS rebinding: each lookup returns the next answer.
 */
final class FakeDNSResolver implements DNSResolverInterface
{
    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param array<string, list<string>|list<list<string>>> $records host => addresses, or host => list of answers
     */
    public function __construct(private array $records = [])
    {
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;
        $answer = $this->records[$host] ?? [];

        if ($answer !== [] && is_array($answer[0])) {
            /** @var list<list<string>> $answer */
            $next = array_shift($answer);
            $this->records[$host] = $answer === [] ? $next : $answer;

            return $next;
        }

        /** @var list<string> $answer */
        return $answer;
    }
}
