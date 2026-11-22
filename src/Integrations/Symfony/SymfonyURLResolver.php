<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Symfony;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Request URLs from Symfony HttpFoundation (optional dependency symfony/http-foundation).
 *
 * Uses the current request of the RequestStack. Symfony's trusted proxies and trusted hosts
 * apply; a Host that Symfony rejects (SuspiciousOperationException) makes every method return null.
 *
 * full() uses the request URI exactly as received: Request::getUri() is not used because it
 * re-orders the query string.
 *
 * Register it as a service and pass it to the UrlKit class, e.g. in a kernel boot listener:
 *     UrlKit::setResolver($container->get(SymfonyURLResolver::class));
 */
final class SymfonyURLResolver implements URLResolverInterface
{
    public function __construct(private readonly RequestStack $requests)
    {
    }

    public function current(): ?string
    {
        $full = $this->full();

        return $full === null ? null : explode('?', $full, 2)[0];
    }

    public function full(): ?string
    {
        return $this->safely(
            static fn (Request $request): string => $request->getSchemeAndHttpHost() . $request->getRequestUri(),
        );
    }

    public function previous(): ?string
    {
        return NativeURLResolver::webURL($this->requests->getCurrentRequest()?->headers->get('referer'));
    }

    /**
     * Scheme, host, non-default port and base URL (the front controller directory or script).
     */
    public function root(): ?string
    {
        return $this->safely(
            static fn (Request $request): string => rtrim(
                $request->getSchemeAndHttpHost() . $request->getBaseUrl(),
                '/',
            ),
        );
    }

    /**
     * @param callable(Request): string $read
     */
    private function safely(callable $read): ?string
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        try {
            // Symfony throws SuspiciousOperationException for an untrusted Host only on the first
            // call; later calls return "". Treat an empty host as untrusted too.
            if ($request->getHost() === '') {
                return null;
            }

            return NativeURLResolver::webURL($read($request));
        } catch (SuspiciousOperationException) {
            return null;
        }
    }
}
