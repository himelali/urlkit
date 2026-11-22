<?php

declare(strict_types=1);

namespace Himelali\URLKit\Contracts;

use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Network\HttpResponse;

/**
 * Sends one HTTP request for the network diagnostics. Implementations MUST:
 *  - never follow redirects;
 *  - connect only to $target->addresses (no new DNS lookup, no proxy);
 *  - allow only http and https;
 *  - verify after connecting that the peer address is one of $target->addresses.
 */
interface HttpTransportInterface
{
    /**
     * @param 'HEAD'|'GET' $method
     *
     * @throws URLException       when the request fails
     * @throws UnsafeURLException when the connection was made to an address that was not vetted
     */
    public function send(string $method, ConnectionTarget $target, float $timeout): HttpResponse;
}
