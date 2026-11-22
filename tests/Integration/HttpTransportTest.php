<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Guzzle\GuzzleTransport;
use Himelali\URLKit\Integrations\Native\CurlTransport;
use Himelali\URLKit\Managers\NetworkManager;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Network\HttpResponse;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\Tests\Support\LocalServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Real transports against the PHP built-in server on 127.0.0.1 (no internet access).
 */
#[RequiresPhpExtension('curl')]
final class HttpTransportTest extends TestCase
{
    private static ?LocalServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = LocalServer::start(dirname(__DIR__) . '/Support/server-router.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('The PHP built-in server could not be started.');
        }
    }

    /**
     * @return iterable<string, array{callable(): HttpTransportInterface}>
     */
    public static function transports(): iterable
    {
        yield 'curl' => [static fn (): HttpTransportInterface => new CurlTransport()];
        yield 'guzzle' => [static fn (): HttpTransportInterface => new GuzzleTransport()];
    }

    private function network(HttpTransportInterface $transport): NetworkManager
    {
        // "urlkit.test" does not exist in real DNS: requests to it only work because the
        // connection is pinned to the address returned by the (fake) resolver.
        $dns = new FakeDNSResolver(['urlkit.test' => ['127.0.0.1']]);
        $policy = SecurityPolicy::forOutboundRequests()->withPrivateNetworks()->withAllowedPorts(null);

        return new NetworkManager(new SecurityManager(dns: $dns), $transport, policy: $policy, timeout: 5.0);
    }

    private function port(): int
    {
        return (self::$server ?? throw new \LogicException('No server.'))->port;
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testStatusAndHeaders(callable $transport): void
    {
        $network = $this->network($transport());
        $response = $network->request('http://127.0.0.1:' . $this->port() . '/ok');

        self::assertSame(200, $response->status);
        self::assertSame('yes', $response->header('X-URLKit'));
        self::assertSame('127.0.0.1', $response->address);
        self::assertSame(404, $network->httpStatus('http://127.0.0.1:' . $this->port() . '/missing'));
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testConnectionIsPinnedToTheVettedAddress(callable $transport): void
    {
        $response = $this->network($transport())->request('http://urlkit.test:' . $this->port() . '/ok');

        self::assertSame(200, $response->status, 'Only possible with CURLOPT_RESOLVE pinning.');
        self::assertSame('127.0.0.1', $response->address);
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testRedirectsAreFollowedAndChecked(callable $transport): void
    {
        $network = $this->network($transport());
        $base = 'http://urlkit.test:' . $this->port();

        self::assertSame([
            ['url' => $base . '/redirect', 'status' => 302],
            ['url' => $base . '/ok', 'status' => 200],
        ], array_map(
            static fn (HttpResponse $r): array => $r->toArray(),
            $network->redirectChain($base . '/redirect'),
        ));
        self::assertSame($base . '/ok', $network->finalURL($base . '/relative-redirect'));
        self::assertTrue($network->isReachable($base . '/redirect'));
        self::assertFalse($network->isReachable($base . '/to-file'), 'The file:// redirect target is refused.');
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testHeadFallsBackToGet(callable $transport): void
    {
        self::assertSame(
            200,
            $this->network($transport())->httpStatus('http://urlkit.test:' . $this->port() . '/head-not-allowed'),
        );
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testConnectionTimeAddressVerification(callable $transport): void
    {
        // Simulates a target/transport mismatch: the pin is for another host name, so the
        // connection goes to 127.0.0.1, which is not in the vetted list. The transport must notice.
        $probe = '/unvetted-' . bin2hex(random_bytes(4));
        $target = new ConnectionTarget(
            'http://127.0.0.1:' . $this->port() . $probe,
            'other.test',
            $this->port(),
            ['10.9.9.9'],
        );

        try {
            $transport()->send('HEAD', $target, 5.0);
            self::fail('Expected UnsafeURLException.');
        } catch (UnsafeURLException $e) {
            self::assertStringContainsString('not one of the vetted addresses', $e->getMessage());
        }

        $received = (self::$server ?? throw new \LogicException('No server.'))->received();
        if (defined('CURLOPT_PREREQFUNCTION')) {
            // PHP 8.4+: the peer is checked after connecting and BEFORE the request is sent.
            self::assertNotContains('HEAD ' . $probe, $received, 'The request must never reach an unvetted address.');
        } else {
            self::assertContains(
                'HEAD ' . $probe,
                $received,
                'Before PHP 8.4 only the post-transfer check is available.',
            );
        }
    }

    /**
     * @param callable(): HttpTransportInterface $transport
     */
    #[DataProvider('transports')]
    public function testConnectionFailure(callable $transport): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $closedPort = (int) substr($name, (int) strrpos($name, ':') + 1);

        $target = new ConnectionTarget(
            'http://127.0.0.1:' . $closedPort . '/',
            '127.0.0.1',
            $closedPort,
            ['127.0.0.1'],
        );

        $this->expectException(URLException::class);
        $transport()->send('HEAD', $target, 2.0);
    }
}
