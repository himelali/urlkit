<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Network;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Integrations\Guzzle\GuzzleTransport;
use Himelali\URLKit\Network\ConnectionTarget;
use PHPUnit\Framework\TestCase;

/**
 * GuzzleTransport behavior that needs no server (real transfers are in Integration\HttpTransportTest).
 */
final class GuzzleTransportTest extends TestCase
{
    public function testWithoutCurlHandlerFailsClosed(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200)]))]);
        $target = new ConnectionTarget('http://urlkit.test/ok', 'urlkit.test', 80, ['127.0.0.1']);

        try {
            (new GuzzleTransport($client))->send('HEAD', $target, 1.0);
            self::fail('Expected UnsafeURLException.');
        } catch (UnsafeURLException $e) {
            self::assertStringContainsString('could not be verified', $e->getMessage());
        }
    }
}
