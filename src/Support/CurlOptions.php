<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

use Closure;
use Himelali\URLKit\Network\ConnectionTarget;

/**
 * Curl options that only exist in newer PHP/libcurl versions, shared by the curl and Guzzle
 * transports.
 *
 * @internal
 */
final class CurlOptions
{
    /**
     * The value of a curl constant, or null when this PHP build does not define it as an integer.
     */
    public static function constant(string $name): ?int
    {
        $value = defined($name) ? constant($name) : null;

        return is_int($value) ? $value : null;
    }

    /**
     * CURLOPT_PREREQFUNCTION (PHP 8.4+, libcurl 7.80+): runs after connecting but BEFORE the request
     * is sent, so an unvetted peer never receives it. $refused receives the rejected address.
     *
     * Returns an empty array when unsupported; transports then rely on their post-transfer check.
     *
     * @return array<int, Closure>
     */
    public static function verifyPeerBeforeSending(ConnectionTarget $target, ?string &$refused): array
    {
        $option = self::constant('CURLOPT_PREREQFUNCTION');
        $ok = self::constant('CURL_PREREQFUNC_OK');
        $abort = self::constant('CURL_PREREQFUNC_ABORT');
        if ($option === null || $ok === null || $abort === null) {
            return [];
        }

        return [$option => static function (mixed $handle, string $peer) use ($target, &$refused, $ok, $abort): int {
            $address = IPAddress::normalize($peer);
            if ($address === null || !$target->allows($address)) {
                $refused = $address ?? $peer;

                return $abort;
            }

            return $ok;
        }];
    }
}
