<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Native;

use Himelali\URLKit\Contracts\DNSResolverInterface;
use Himelali\URLKit\Support\IPAddress;
use Throwable;

/**
 * DNS resolution with PHP's built-in functions.
 *
 * Returns the union of the system resolver (gethostbynamel(), which honors the hosts file like
 * the actual connection will) and DNS A/AAAA records (dns_get_record()), so an address reachable
 * through either path is checked. IP literals are returned without any lookup.
 *
 * Lookups block and may be slow; they happen only when this resolver is called explicitly.
 */
final class NativeDNSResolver implements DNSResolverInterface
{
    public function resolve(string $host): array
    {
        $host = rtrim($host, '.');
        if ($host === '') {
            return [];
        }

        $literal = IPAddress::normalize($host);
        if ($literal !== null) {
            return [$literal];
        }

        $addresses = [];

        foreach ($this->quietly(static fn (): array|false => gethostbynamel($host)) ?: [] as $ip) {
            $addresses[] = $ip;
        }

        $records = $this->quietly(static fn (): array|false => dns_get_record($host, DNS_A | DNS_AAAA));
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        $normalized = [];
        foreach ($addresses as $address) {
            $ip = IPAddress::normalize($address);
            if ($ip !== null) {
                $normalized[$ip] = true;
            }
        }

        return array_map(strval(...), array_keys($normalized));
    }

    /**
     * Runs a lookup without letting PHP warnings (e.g. "DNS Query failed") escape.
     *
     * @template T
     *
     * @param callable(): T $lookup
     *
     * @return T|false
     */
    private function quietly(callable $lookup): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $lookup();
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
