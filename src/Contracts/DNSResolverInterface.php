<?php

declare(strict_types=1);

namespace Himelali\URLKit\Contracts;

/**
 * Resolves a hostname to IP addresses. Used only by explicit DNS checks
 * (SecurityManager::checkResolved()); parsing and validation never resolve names.
 */
interface DNSResolverInterface
{
    /**
     * Every IPv4 and IPv6 address the host resolves to; an empty list when it does not resolve.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
