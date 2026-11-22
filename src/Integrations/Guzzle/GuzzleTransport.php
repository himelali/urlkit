<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Guzzle;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\CurlTransport;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Support\CurlOptions;
use Himelali\URLKit\Support\IPAddress;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * HTTP transport on Guzzle (optional dependency guzzlehttp/guzzle).
 *
 * Address pinning relies on Guzzle's cURL handler (CURLOPT_RESOLVE); without a client argument, a
 * client on CurlHandler is created. The peer address reported by the handler is verified after every
 * request; when it is missing (a non-cURL handler) or not one of the vetted addresses, the transport
 * fails with UnsafeURLException, so a client with another handler is rejected, never silently unpinned.
 * Only headers are read: the transfer is aborted from the on_headers callback.
 */
final class GuzzleTransport implements HttpTransportInterface
{
    private const ABORT = 'urlkit: headers received';

    public function __construct(private readonly ?ClientInterface $client = null)
    {
        if (!interface_exists(ClientInterface::class)) {
            throw new URLException('GuzzleTransport requires guzzlehttp/guzzle: composer require guzzlehttp/guzzle');
        }
    }

    public function send(string $method, ConnectionTarget $target, float $timeout): HttpResponse
    {
        $peer = null;
        $response = null;
        $refused = null;

        // Verify the peer before the request is sent where supported (PHP 8.4+, libcurl 7.80+).
        $curl = [
            CURLOPT_RESOLVE => $target->curlResolveEntries(),
        ] + CurlOptions::verifyPeerBeforeSending($target, $refused);
        $client = $this->client ?? new Client(['handler' => HandlerStack::create(new CurlHandler())]);

        try {
            $client->request($method, $target->url, [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::PROTOCOLS => ['http', 'https'],
                RequestOptions::PROXY => ['no' => ['*']],
                RequestOptions::TIMEOUT => $timeout,
                RequestOptions::CONNECT_TIMEOUT => $timeout,
                RequestOptions::HEADERS => ['User-Agent' => CurlTransport::USER_AGENT],
                RequestOptions::CURL => $curl,
                RequestOptions::ON_HEADERS => static function (ResponseInterface $headers) use (&$response): void {
                    $response = $headers;

                    throw new RuntimeException(self::ABORT); // Stop before the body is downloaded.
                },
                RequestOptions::ON_STATS => static function (TransferStats $stats) use (&$peer): void {
                    $peer = $stats->getHandlerStats()['primary_ip'] ?? null;
                },
            ]);
        } catch (GuzzleException $e) {
            if ($refused !== null) {
                throw UnsafeURLException::because($target->url, sprintf(
                    'the connection was made to %s, which is not one of the vetted addresses; the request was not sent',
                    $refused,
                ));
            }
            if (!$response instanceof ResponseInterface) {
                throw new URLException(
                    sprintf('The request to "%s" failed: %s', $target->host, $e->getMessage()),
                    0,
                    $e,
                );
            }
        }

        if (!$response instanceof ResponseInterface) {
            throw new URLException(sprintf('The request to "%s" returned no response.', $target->host));
        }

        $address = is_string($peer) ? IPAddress::normalize($peer) : null;
        if ($address === null || !$target->allows($address)) {
            throw UnsafeURLException::because($target->url, $address === null
                ? 'the connection address could not be verified (GuzzleTransport needs Guzzle\'s cURL handler)'
                : sprintf('the connection was made to %s, which is not one of the vetted addresses', $address));
        }

        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower((string) $name)] = array_values(array_map(strval(...), $values));
        }

        return new HttpResponse($target->url, $response->getStatusCode(), $headers, $address);
    }
}
