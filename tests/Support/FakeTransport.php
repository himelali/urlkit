<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Support;

use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Network\HttpResponse;

/**
 * Scripted transport: URL (and optionally "METHOD URL") => [status, headers]. Records every request.
 */
final class FakeTransport implements HttpTransportInterface
{
    /** @var list<array{method: string, url: string, addresses: list<string>}> */
    public array $requests = [];

    /**
     * @param array<string, array{0: int, 1?: array<string, list<string>>}> $responses
     */
    public function __construct(private readonly array $responses)
    {
    }

    public function send(string $method, ConnectionTarget $target, float $timeout): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $target->url, 'addresses' => $target->addresses];

        $response = $this->responses[$method . ' ' . $target->url] ?? $this->responses[$target->url]
            ?? throw new URLException('FakeTransport has no response for ' . $method . ' ' . $target->url);

        return new HttpResponse($target->url, $response[0], $response[1] ?? [], $target->addresses[0]);
    }
}
