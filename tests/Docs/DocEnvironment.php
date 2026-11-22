<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Docs;

use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\Tests\Support\FakeTransport;

/**
 * The environment every documentation example runs in (stated in README.md):
 *  - application root https://example.com, current request GET https://example.com/products?page=2
 *    with the Referer https://www.google.com/search?q=urlkit;
 *  - a configured signing key;
 *  - deterministic DNS and HTTP: examples never touch the network.
 */
final class DocEnvironment
{
    public const SIGNING_KEY = 'documentation-signing-key-0123456789abcdefghijklmnop';

    public static function services(): Services
    {
        $dns = new FakeDNSResolver([
            'example.com' => ['93.184.216.34'],
            'www.example.com' => ['93.184.216.34'],
            'api.example.com' => ['93.184.216.35'],
            'hooks.example.com' => ['10.0.0.9'],
        ]);

        $transport = new FakeTransport([
            'http://example.com/' => [301, ['location' => ['https://example.com/']]],
            'https://example.com/' => [200, ['content-type' => ['text/html; charset=UTF-8']]],
            'https://example.com/old-page' => [301, ['location' => ['/new-page']]],
            'https://example.com/new-page' => [200, ['content-type' => ['text/html']]],
            'https://example.com/missing' => [404],
            'https://example.com/go' => [302, ['location' => ['http://169.254.169.254/latest/meta-data/']]],
        ]);

        $resolver = new NativeURLResolver([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/products?page=2',
            'SCRIPT_NAME' => '/index.php',
            'HTTP_REFERER' => 'https://www.google.com/search?q=urlkit',
        ], root: 'https://example.com');

        return Services::create(new Config(
            dnsResolver: $dns,
            signingKey: self::SIGNING_KEY,
            httpTransport: $transport,
        ), $resolver);
    }
}
