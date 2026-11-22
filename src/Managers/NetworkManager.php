<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\CurlTransport;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Optional network diagnostics. Nothing here runs unless one of these methods is called.
 *
 * Every request, including every redirect hop, is SSRF-checked first:
 *  1. SecurityManager::checkResolved() under the policy (default: SecurityPolicy::forOutboundRequests(),
 *     so private networks are refused and only ports 80/443 are allowed);
 *  2. the transport connects only to the vetted addresses and verifies the peer address afterwards;
 *  3. redirects are followed manually; every Location is resolved and checked again from step 1,
 *     with loop detection and a hop limit.
 * Only status codes and headers are read; response bodies are never downloaded in full.
 *
 * The transport defaults to CurlTransport (ext-curl); configure another one with Config::$httpTransport.
 */
final class NetworkManager
{
    public function __construct(
        private readonly SecurityManager $security,
        private readonly ?HttpTransportInterface $transport = null,
        private readonly Builder $builder = new Builder(),
        private readonly ?SecurityPolicy $policy = null,
        private readonly int $maxRedirects = 5,
        private readonly float $timeout = 5.0,
    ) {
        if ($maxRedirects < 0 || $timeout <= 0) {
            throw URLException::invalidArgument('maxRedirects must be >= 0 and timeout must be positive.');
        }
    }

    /**
     * A single checked request (HEAD, falling back to GET when the server rejects HEAD with 405/501).
     * Redirects are not followed.
     *
     * @throws UnsafeURLException when the URL fails the security check
     * @throws URLException       when the request fails
     */
    public function request(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): HttpResponse
    {
        $response = $this->send('HEAD', $url, $policy);

        return in_array($response->status, [405, 501], true) ? $this->send('GET', $url, $policy) : $response;
    }

    /**
     * The status code of the URL itself (redirects are not followed).
     */
    public function httpStatus(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): int
    {
        return $this->request($url, $policy)->status;
    }

    /**
     * Response headers of the URL itself, with lowercase names.
     *
     * @return array<string, list<string>>
     */
    public function responseHeaders(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): array
    {
        return $this->request($url, $policy)->headers;
    }

    /**
     * Every response from the URL to the final destination. The last entry is not a redirect.
     *
     * @return non-empty-list<HttpResponse>
     *
     * @throws UnsafeURLException when the URL or any redirect target fails the security check
     * @throws URLException       on request failures, redirect loops or too many redirects
     */
    public function redirectChain(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): array
    {
        $current = URLComponents::from($url)->withoutFragment();
        $chain = [];
        $visited = [];

        while (true) {
            $response = $this->request($current, $policy);
            $chain[] = $response;
            $visited[$current->toString()] = true;

            $location = $response->isRedirect() ? $response->header('location') : null;
            if ($location === null) {
                return $chain;
            }

            if (count($chain) > $this->maxRedirects) {
                throw new URLException(sprintf('Too many redirects (more than %d).', $this->maxRedirects));
            }

            try {
                $current = $this->builder->resolve($current, $location)->withoutFragment();
            } catch (InvalidURLException $e) {
                throw new URLException(
                    sprintf('The redirect from "%s" has an invalid Location.', $response->url),
                    0,
                    $e,
                );
            }

            if (isset($visited[$current->toString()])) {
                throw new URLException(sprintf('Redirect loop detected at "%s".', $current->toString()));
            }
        }
    }

    /**
     * The URL reached after following redirects.
     */
    public function finalURL(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): string
    {
        $chain = $this->redirectChain($url, $policy);

        return $chain[count($chain) - 1]->url;
    }

    /**
     * Whether the URL, after redirects, answers with a status below 400. Never throws: unsafe URLs,
     * failed requests and redirect problems all return false.
     */
    public function isReachable(string|Stringable|URLComponents $url, ?SecurityPolicy $policy = null): bool
    {
        try {
            $chain = $this->redirectChain($url, $policy);
        } catch (URLException) {
            return false;
        }

        return $chain[count($chain) - 1]->status < 400;
    }

    /**
     * @param 'HEAD'|'GET' $method
     */
    private function send(string $method, string|Stringable|URLComponents $url, ?SecurityPolicy $policy): HttpResponse
    {
        $result = $this->security->checkResolved(
            $url instanceof URLComponents ? $url : (string) $url,
            $policy ?? $this->policy ?? SecurityPolicy::forOutboundRequests(),
        );

        if (!$result->isSafe()) {
            throw UnsafeURLException::fromResult($result);
        }

        $target = $this->security->connectionTarget($result)
            ?? throw UnsafeURLException::because(
                $result->url(),
                'network diagnostics need an absolute http(s) URL with a resolvable host',
            );

        return ($this->transport ?? new CurlTransport())->send($method, $target, $this->timeout);
    }
}
