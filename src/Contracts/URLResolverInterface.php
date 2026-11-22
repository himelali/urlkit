<?php

declare(strict_types=1);

namespace Himelali\URLKit\Contracts;

/**
 * Supplies request-specific URLs (current request, referrer, application root).
 *
 * The core library never reads $_SERVER or a framework request directly; it asks a resolver.
 * Each method returns null when the information is not available (for example in a CLI process).
 */
interface URLResolverInterface
{
    /**
     * The current request URL without its query string.
     */
    public function current(): ?string;

    /**
     * The current request URL including its query string.
     */
    public function full(): ?string;

    /**
     * The previous URL (usually the Referer header).
     */
    public function previous(): ?string;

    /**
     * The application root URL: scheme, host, non-default port and base path, without a trailing slash.
     */
    public function root(): ?string;
}
