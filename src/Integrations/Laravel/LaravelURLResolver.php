<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Laravel;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;

/**
 * Request URLs from Laravel's URL generator (optional dependency illuminate/routing).
 *
 * The "url" and "request" services are resolved from the container on every call, so the resolver
 * always sees the current request, also under Laravel Octane. Host validation, trusted proxies and
 * UrlKit::forceRootUrl()/forceScheme() are honored because Laravel's own generator is used.
 *
 * previous() returns the Referer when it is a valid http(s) URL, otherwise the session's previous
 * URL, otherwise null (unlike url()->previous(), which falls back to the root).
 *
 * Every returned URL must be a valid absolute http(s) URL with a host; anything else (for example
 * the empty host Symfony reports for an untrusted Host after its first exception) gives null.
 */
final class LaravelURLResolver implements URLResolverInterface
{
    public function __construct(private readonly Container $app)
    {
    }

    public function current(): ?string
    {
        return NativeURLResolver::webURL($this->generator()?->current());
    }

    public function full(): ?string
    {
        return NativeURLResolver::webURL($this->generator()?->full());
    }

    /**
     * @throws BindingResolutionException
     */
    public function previous(): ?string
    {
        $request = $this->request();
        if ($request === null) {
            return null;
        }

        $referer = NativeURLResolver::webURL($request->headers->get('referer'));
        if ($referer !== null) {
            return $referer;
        }

        return $request->hasSession() ? NativeURLResolver::webURL($request->session()->previousUrl()) : null;
    }

    public function root(): ?string
    {
        $generator = $this->generator();

        return $generator === null ? null : NativeURLResolver::webURL(rtrim($generator->to('/'), '/'));
    }

    private function generator(): ?UrlGenerator
    {
        if (!$this->app->bound('url')) {
            return null;
        }

        $generator = $this->app->make('url');

        return $generator instanceof UrlGenerator ? $generator : null;
    }

    /**
     * @throws BindingResolutionException
     */
    private function request(): ?Request
    {
        if (!$this->app->bound('request')) {
            return null;
        }

        $request = $this->app->make('request');

        return $request instanceof Request ? $request : null;
    }
}
