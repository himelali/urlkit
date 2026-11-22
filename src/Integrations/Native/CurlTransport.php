<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Native;

use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Support\CurlOptions;
use Himelali\URLKit\Support\IPAddress;

/**
 * HTTP transport on ext-curl, for the network diagnostics.
 *
 *  - CURLOPT_RESOLVE pins the connection to the vetted addresses (no second DNS lookup);
 *  - proxies are disabled, including environment variables (a proxy would resolve the name itself);
 *  - redirects are never followed, and only http and https are allowed;
 *  - after the transfer, the peer address (CURLINFO_PRIMARY_IP) must be one of the vetted ones;
 *  - only headers are read: the body download is aborted after the first byte.
 */
final class CurlTransport implements HttpTransportInterface
{
    public const USER_AGENT = 'Himelali-URLKit';

    /**
     * @throws URLException when ext-curl is not installed
     */
    public function __construct()
    {
        if (!function_exists('curl_init')) {
            throw URLException::missingExtension('curl', 'network diagnostics with CurlTransport');
        }
    }

    public function send(string $method, ConnectionTarget $target, float $timeout): HttpResponse
    {
        $headers = [];
        $milliseconds = max(1, (int) round($timeout * 1000));
        $handle = curl_init();

        $options = [
            CURLOPT_URL => $target->url,
            CURLOPT_RESOLVE => $target->curlResolveEntries(),
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HEADERFUNCTION => static function (mixed $handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = []; // A new response (e.g. after "100 Continue").
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))][] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static fn (mixed $handle, string $data): int => 0,
        ];
        $options[$method === 'HEAD' ? CURLOPT_NOBODY : CURLOPT_HTTPGET] = true;

        // PHP 8.4+ with libcurl 7.80+: check the peer after connecting but BEFORE the request is sent,
        // so an unvetted peer never receives it. The post-transfer check below stays as a fallback.
        $refused = null;
        $options += CurlOptions::verifyPeerBeforeSending($target, $refused);

        $protocols = CurlOptions::constant('CURLOPT_PROTOCOLS_STR');
        if ($protocols !== null) {
            $options[$protocols] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        curl_setopt_array($handle, $options);
        curl_exec($handle);

        if ($refused !== null) {
            throw UnsafeURLException::because($target->url, sprintf(
                'the connection was made to %s, which is not one of the vetted addresses; the request was not sent',
                $refused,
            ));
        }

        $errno = curl_errno($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $peer = curl_getinfo($handle, CURLINFO_PRIMARY_IP);

        // CURLE_WRITE_ERROR is expected: the body download is aborted on purpose.
        if (!is_int($status) || $status === 0 || ($errno !== 0 && $errno !== CURLE_WRITE_ERROR)) {
            throw new URLException(
                sprintf('The request to "%s" failed: %s.', $target->host, curl_error($handle) ?: 'no response'),
            );
        }

        $address = is_string($peer) ? IPAddress::normalize($peer) : null;
        if ($address === null || !$target->allows($address)) {
            throw UnsafeURLException::because($target->url, sprintf(
                'the connection was made to %s, which is not one of the vetted addresses',
                $address ?? 'an unknown address',
            ));
        }

        return new HttpResponse($target->url, $status, $headers, $address);
    }
}
