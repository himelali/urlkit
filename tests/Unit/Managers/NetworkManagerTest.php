<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\NetworkManager;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class NetworkManagerTest extends TestCase
{
    private const DNS = [
        'example.com' => ['93.184.216.34'],
        'www.example.com' => ['93.184.216.34'],
        'cdn.example.net' => ['151.101.1.1'],
        'internal.attacker.com' => ['10.0.0.5'],
    ];

    /**
     * @param array<string, array{0: int, 1?: array<string, list<string>>}> $responses
     */
    private function network(array $responses, ?FakeTransport &$transport = null, int $maxRedirects = 5): NetworkManager
    {
        $transport = new FakeTransport($responses);

        return new NetworkManager(
            new SecurityManager(dns: new FakeDNSResolver(self::DNS)),
            $transport,
            maxRedirects: $maxRedirects,
        );
    }

    public function testStatusAndHeaders(): void
    {
        $network = $this->network(['https://example.com/' => [200, ['content-type' => ['text/html']]]], $transport);

        self::assertSame(200, $network->httpStatus('https://example.com/'));
        self::assertSame(['content-type' => ['text/html']], $network->responseHeaders('https://example.com/'));
        self::assertSame('HEAD', $transport->requests[0]['method']);
        self::assertSame(
            ['93.184.216.34'],
            $transport->requests[0]['addresses'],
            'The transport receives the vetted addresses.',
        );
    }

    public function testFragmentIsNotSent(): void
    {
        $network = $this->network(['https://example.com/a' => [200]], $transport);

        $network->finalURL('https://example.com/a#section');

        self::assertSame('https://example.com/a', $transport->requests[0]['url']);
    }

    public function testHeadFallsBackToGet(): void
    {
        $network = $this->network(
            ['HEAD https://example.com/' => [405], 'GET https://example.com/' => [200]],
            $transport,
        );

        self::assertSame(200, $network->httpStatus('https://example.com/'));
        self::assertSame(['HEAD', 'GET'], array_column($transport->requests, 'method'));
    }

    public function testRedirectChain(): void
    {
        $network = $this->network([
            'http://example.com/' => [301, ['location' => ['https://example.com/']]],
            'https://example.com/' => [302, ['location' => ['/home']]],
            'https://example.com/home' => [307, ['location' => ['https://www.example.com/home?x=1#frag']]],
            'https://www.example.com/home?x=1' => [200],
        ]);

        $chain = $network->redirectChain('http://example.com/');

        self::assertSame([301, 302, 307, 200], array_map(static fn (HttpResponse $r): int => $r->status, $chain));
        self::assertSame('https://www.example.com/home?x=1', $network->finalURL('http://example.com/'));
        self::assertTrue($network->isReachable('http://example.com/'));
    }

    public function testRedirectToInternalAddressIsBlocked(): void
    {
        $network = $this->network([
            'https://example.com/go' => [302, ['location' => ['http://169.254.169.254/latest/meta-data/']]],
        ], $transport);

        try {
            $network->redirectChain('https://example.com/go');
            self::fail('Expected UnsafeURLException.');
        } catch (UnsafeURLException $e) {
            self::assertContains(Violation::PrivateNetwork, $e->violations());
        }

        self::assertCount(1, $transport->requests, 'The internal address was never requested.');
    }

    public function testRedirectToNameResolvingInsideIsBlocked(): void
    {
        $network = $this->network(
            ['https://example.com/go' => [302, ['location' => ['https://internal.attacker.com/']]]],
            $transport,
        );

        try {
            $network->finalURL('https://example.com/go');
            self::fail('Expected UnsafeURLException.');
        } catch (UnsafeURLException $e) {
            self::assertSame([Violation::ResolvesToPrivateNetwork], $e->violations());
        }

        self::assertCount(1, $transport->requests);
    }

    public function testRedirectToOtherSchemesIsBlocked(): void
    {
        $network = $this->network(['https://example.com/go' => [302, ['location' => ['file:///etc/passwd']]]]);

        $this->expectException(UnsafeURLException::class);
        $network->redirectChain('https://example.com/go');
    }

    public function testUnsafeUrlsNeverReachTheTransport(): void
    {
        $network = $this->network([], $transport);

        $urls = [
            'http://localhost/',
            'http://127.0.0.1/',
            'http://[::1]/',
            'http://2130706433/',
            'https://internal.attacker.com/',
            'https://example.com:8443/',
            'ftp://example.com/',
            '/relative',
        ];
        foreach ($urls as $url) {
            self::assertFalse($network->isReachable($url), $url);
        }

        self::assertSame([], $transport->requests);
    }

    public function testExplicitPolicyCanAllowInternalHosts(): void
    {
        $network = $this->network(['http://10.0.0.5/health' => [200]]);

        self::assertSame(
            200,
            $network->httpStatus(
                'http://10.0.0.5/health',
                SecurityPolicy::forOutboundRequests()->withPrivateNetworks(),
            ),
        );
    }

    public function testRedirectLoopIsDetected(): void
    {
        $network = $this->network([
            'https://example.com/a' => [302, ['location' => ['/b']]],
            'https://example.com/b' => [302, ['location' => ['/a']]],
        ]);

        $this->expectException(URLException::class);
        $this->expectExceptionMessage('Redirect loop');
        $network->redirectChain('https://example.com/a');
    }

    public function testTooManyRedirects(): void
    {
        $responses = [];
        for ($i = 0; $i < 5; $i++) {
            $responses['https://example.com/' . $i] = [302, ['location' => ['/' . ($i + 1)]]];
        }
        $responses['https://example.com/5'] = [200];

        self::assertSame(
            'https://example.com/5',
            $this->network($responses, maxRedirects: 5)->finalURL('https://example.com/0'),
        );

        $this->expectException(URLException::class);
        $this->expectExceptionMessage('Too many redirects');
        $this->network($responses, maxRedirects: 4)->finalURL('https://example.com/0');
    }

    public function testInvalidLocationIsAnError(): void
    {
        $network = $this->network(['https://example.com/' => [302, ['location' => ['https://exa mple.com/']]]]);

        $this->expectException(URLException::class);
        $network->redirectChain('https://example.com/');
    }

    public function testRedirectWithoutLocationIsFinal(): void
    {
        self::assertSame(
            304,
            $this->network(['https://example.com/' => [304]])->redirectChain('https://example.com/')[0]->status,
        );
    }

    public function testIsReachable(): void
    {
        $network = $this->network([
            'https://example.com/ok' => [204],
            'https://example.com/gone' => [404],
            'https://example.com/error' => [500],
        ]);

        self::assertTrue($network->isReachable('https://example.com/ok'));
        self::assertFalse($network->isReachable('https://example.com/gone'));
        self::assertFalse($network->isReachable('https://example.com/error'));
        self::assertFalse($network->isReachable('https://example.com/unscripted'), 'Transport failures return false.');
        self::assertFalse($network->isReachable('not a url'));
    }

    public function testInvalidConfiguration(): void
    {
        $this->expectException(URLException::class);

        new NetworkManager(new SecurityManager(), timeout: 0);
    }

    public function testHttpResponseHelpers(): void
    {
        $response = new HttpResponse('https://example.com/', 301, ['location' => ['/new']]);

        self::assertTrue($response->isRedirect());
        self::assertFalse($response->isSuccessful());
        self::assertSame('/new', $response->header('Location'));
        self::assertNull($response->header('x-missing'));
        self::assertSame(['url' => 'https://example.com/', 'status' => 301], $response->toArray());
        self::assertFalse(
            (new HttpResponse('https://example.com/', 301))->isRedirect(),
            'A 3xx without Location is not a redirect.',
        );
        self::assertTrue((new HttpResponse('https://example.com/', 200))->isSuccessful());
    }
}
