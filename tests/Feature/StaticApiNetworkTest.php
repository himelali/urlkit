<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\Tests\Support\FakeTransport;
use Himelali\URLKit\UrlKit;
use PHPUnit\Framework\TestCase;

/**
 * Section R through the facade, configured with a fake transport and fake DNS.
 */
final class StaticApiNetworkTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport([
            'http://example.com/' => [301, ['location' => ['https://example.com/']]],
            'https://example.com/' => [200, ['server' => ['test']]],
            'https://example.com/leak' => [302, ['location' => ['http://10.0.0.1/admin']]],
        ]);

        UrlKit::useServices(Services::create(new Config(
            dnsResolver: new FakeDNSResolver(['example.com' => ['93.184.216.34']]),
            httpTransport: $this->transport,
            maxRedirects: 3,
        )));
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    public function testDiagnostics(): void
    {
        self::assertTrue(UrlKit::isReachable('http://example.com/'));
        self::assertSame(301, UrlKit::httpStatus('http://example.com/'));
        self::assertSame(['server' => ['test']], UrlKit::responseHeaders('https://example.com/'));
        self::assertSame(
            [['url' => 'http://example.com/', 'status' => 301], ['url' => 'https://example.com/', 'status' => 200]],
            UrlKit::redirectChain('http://example.com/'),
        );
        self::assertSame('https://example.com/', UrlKit::finalURL('http://example.com/'));
    }

    public function testNothingRunsImplicitly(): void
    {
        UrlKit::isValid('https://example.com/');
        UrlKit::isSafeURL('https://example.com/');
        UrlKit::normalize('https://example.com/');
        UrlKit::make('https://example.com/')->isSafe();

        self::assertSame([], $this->transport->requests, 'Only the explicit diagnostics methods send requests.');
    }

    public function testRedirectToPrivateNetworkIsRefused(): void
    {
        self::assertFalse(UrlKit::isReachable('https://example.com/leak'));

        $this->expectException(UnsafeURLException::class);
        UrlKit::finalURL('https://example.com/leak');
    }

    public function testPolicyCanBePassedPerCall(): void
    {
        $this->expectException(UnsafeURLException::class);

        UrlKit::httpStatus('http://example.com/', (new SecurityPolicy())->withAllowedSchemes(['https']));
    }
}
