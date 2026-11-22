<?php

declare(strict_types=1);

namespace Himelali\URLKit\Network;

/**
 * Where a vetted request may connect: the URL, its ASCII host and effective port, and the IP
 * addresses that passed the security check. Transports must connect to these addresses only.
 */
final readonly class ConnectionTarget
{
    /**
     * @param non-empty-string       $url
     * @param non-empty-string       $host
     * @param non-empty-list<string> $addresses
     */
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public array $addresses,
    ) {
    }

    /**
     * CURLOPT_RESOLVE entries ("host:port:address"); IPv6 addresses are bracketed.
     *
     * @return list<string>
     */
    public function curlResolveEntries(): array
    {
        // IP-literal URLs are never resolved, so there is nothing to pin.
        if ($this->host[0] === '[' || filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        return array_map(
            fn (string $ip): string => $this->host . ':' . $this->port . ':' . (str_contains(
                $ip,
                ':',
            ) ? '[' . $ip . ']' : $ip),
            $this->addresses,
        );
    }

    public function allows(string $address): bool
    {
        return in_array($address, $this->addresses, true);
    }
}
