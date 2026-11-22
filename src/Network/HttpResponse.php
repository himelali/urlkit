<?php

declare(strict_types=1);

namespace Himelali\URLKit\Network;

/**
 * Status and headers of one HTTP response (the body is never read).
 */
final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers Lowercase header names
     */
    public function __construct(
        public string $url,
        public int $status,
        public array $headers = [],
        public ?string $address = null,
    ) {
    }

    /**
     * The first value of a header (case-insensitive name), or null.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * A 3xx response with a Location header.
     */
    public function isRedirect(): bool
    {
        return $this->status >= 300 && $this->status < 400 && $this->header('location') !== null;
    }

    /**
     * @return array{url: string, status: int}
     */
    public function toArray(): array
    {
        return ['url' => $this->url, 'status' => $this->status];
    }
}
