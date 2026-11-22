<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
use Himelali\URLKit\ValueObjects\URLTemplate;
use PHPUnit\Framework\TestCase;

/**
 * Facade coverage for sections J (slugs), L (SEO), M (templates), N (assets), O (protocols)
 * and P (signed URLs), wired through configuration.
 */
final class StaticApiPhase9Test extends TestCase
{
    private const KEY = 'facade-key-0123456789-abcdefghijklmnopqrstuvwxyz';

    protected function setUp(): void
    {
        UrlKit::useServices(Services::create(
            new Config(signingKey: self::KEY, cdnUrl: 'https://cdn.example.net'),
            new NativeURLResolver(
                [
                    'HTTP_HOST' => 'example.com',
                    'HTTPS' => 'on',
                    'REQUEST_URI' => '/app/blog/post?utm_source=x&id=1',
                    'SCRIPT_NAME' => '/app/index.php',
                ],
            ),
        ));
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    public function testSlugs(): void
    {
        self::assertSame('creme-brulee', UrlKit::slug('Crème Brûlée'));
        self::assertSame('creme_brulee', UrlKit::slugify('Crème Brûlée', '_'));
        self::assertSame('ঢাকা-শহর', UrlKit::sanitize('ঢাকা শহর'));
        self::assertSame('hello world', UrlKit::unslug('hello-world'));
        self::assertTrue(UrlKit::isSlug('hello-world'));
        self::assertSame('Creme', UrlKit::transliterate('Crème'));
        self::assertSame('Hello World', UrlKit::slugToTitle('hello-world'));
    }

    public function testSeo(): void
    {
        self::assertSame(
            'https://example.com/app/blog/post?id=1',
            UrlKit::canonicalUrl(),
            'Defaults to the current request URL.',
        );
        self::assertSame(
            'https://example.com/app/docs',
            UrlKit::canonicalUrl('docs'),
            'Relative input resolves against the root.',
        );
        self::assertSame('https://example.com/a', UrlKit::openGraphUrl('https://example.com/a#x'));
        self::assertSame('https://example.com/app/blog/post?id=1', UrlKit::openGraphUrl());
        self::assertSame(
            'https://example.com/bn/about',
            UrlKit::alternateUrl('https://example.com/en/about', 'bn', 'path', ['en', 'bn']),
        );
        self::assertSame(
            ['en' => 'https://example.com/en/x', 'x-default' => 'https://example.com/x'],
            UrlKit::hreflang('https://example.com/x', ['en']),
        );
        self::assertSame(
            'https://example.com/?utm_source=mail&utm_medium=email',
            UrlKit::addUTM('https://example.com/', 'mail', 'email'),
        );
        self::assertSame(['source' => 'mail'], UrlKit::getUTM('https://example.com/?utm_source=mail'));
        self::assertSame('https://example.com/?a=1', UrlKit::removeUTM('https://example.com/?a=1&utm_source=mail'));
        self::assertSame('https://example.com/?a=1', UrlKit::stripTracking('https://example.com/?a=1&gclid=x'));
        self::assertSame('https://example.com/?ref=p', UrlKit::addTracking('https://example.com/', ['ref' => 'p']));
        self::assertSame(['gclid' => 'x'], UrlKit::getTracking('https://example.com/?a=1&gclid=x'));
    }

    public function testCanonicalUrlWithoutRequestNeedsAnUrl(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        $this->expectException(URLException::class);
        UrlKit::canonicalUrl();
    }

    public function testTemplates(): void
    {
        self::assertInstanceOf(URLTemplate::class, UrlKit::template('/users/{id}'));
        self::assertSame('/users/7', UrlKit::compile('/users/{id}')->expand(['id' => 7]));
        self::assertSame('/users/7', UrlKit::expand('/users/{id}{?page}', ['id' => 7]));
        self::assertSame('/users/7?page=2', UrlKit::fill('/users/{id}{?page}', ['id' => 7, 'page' => 2]));
        self::assertSame(
            '/users/7/posts/hi',
            UrlKit::interpolate('/users/:id/posts/:slug', ['id' => 7, 'slug' => 'hi']),
        );
        self::assertSame(['id', 'page'], UrlKit::extractPlaceholders('/users/{id}{?page}'));
        self::assertTrue(UrlKit::hasPlaceholder('/users/{id}', 'id'));
        self::assertSame(
            'https://api.example.com/v1/users?page=2',
            UrlKitBuilder::template(
                'https://api.example.com/{version}/users{?page}',
                ['version' => 'v1', 'page' => 2],
            )->toString(),
        );
    }

    public function testBuilderTemplateUsesFacadeServices(): void
    {
        self::assertSame(
            'https://api.example.com/x',
            UrlKitBuilder::template('https://api.example.com/{p}', ['p' => 'x'])->toString(),
        );
        self::assertSame(
            'https://api.example.com/x',
            UrlKitBuilder::template('https://api.example.com/{p}', ['p' => 'x'], UrlKit::services())->toString(),
        );
    }

    public function testAssets(): void
    {
        self::assertSame('https://example.com/app/css/app.css', UrlKit::asset('css/app.css'));
        self::assertSame('http://example.com/app/css/app.css', UrlKit::asset('css/app.css', secure: false));
        self::assertSame('https://example.com/app/js/app.js', UrlKit::secureAsset('js/app.js'));
        self::assertSame('https://example.com/app/images/logo.png', UrlKit::image('logo.png'));
        self::assertSame('https://example.com/app/files/a.pdf', UrlKit::file('a.pdf'));
        self::assertSame('https://example.com/app/media/a.mp4', UrlKit::media('a.mp4'));
        self::assertSame('https://example.com/app/storage/a.jpg', UrlKit::storage('a.jpg'));
        self::assertSame('https://example.com/app/robots.txt', UrlKit::public('robots.txt'));
        self::assertSame('https://cdn.example.net/lib.js', UrlKit::cdn('lib.js'));
        self::assertSame('https://example.com/app/app.css?v=3', UrlKit::versioned('app.css', 3));
        self::assertSame('https://example.com/a?v=9', UrlKit::withCacheBuster('https://example.com/a', 9));
    }

    public function testProtocols(): void
    {
        self::assertSame('mailto:a@example.com?subject=Hi', UrlKit::mailto('a@example.com', 'Hi'));
        self::assertSame('tel:+15551234567', UrlKit::tel('+1 555 123 4567'));
        self::assertSame('sms:+15551234567?body=Hi', UrlKit::sms('+15551234567', 'Hi'));
        self::assertSame('https://wa.me/15551234567', UrlKit::whatsapp('+1 555 123 4567'));
        self::assertSame('https://t.me/example_bot', UrlKit::telegram('example_bot'));
        self::assertSame('ftp://ftp.example.com/pub', UrlKit::ftp('ftp.example.com', 'pub'));
        self::assertSame('ws://example.com/chat', UrlKit::websocket('example.com', 'chat'));
        self::assertSame('wss://example.com/chat', UrlKit::secureWebsocket('example.com', 'chat'));
        self::assertSame('myapp://open?id=1', UrlKit::deepLink('myapp', 'open', ['id' => 1]));
    }

    public function testSignedUrls(): void
    {
        $signed = UrlKit::generateSignedURL('https://example.com/download', ['file' => 'a.pdf']);
        $temporary = UrlKit::temporary('https://example.com/download', 600);

        self::assertTrue(UrlKit::verifySignature($signed));
        self::assertFalse(UrlKit::verifySignature(str_replace('a.pdf', 'b.pdf', $signed)));
        self::assertTrue(UrlKit::verifySignature($temporary));
        self::assertFalse(UrlKit::isExpired($temporary));
        self::assertEqualsWithDelta(time() + 600, UrlKit::expireAt($temporary)?->getTimestamp(), 2);
        self::assertNull(UrlKit::expireAt($signed));
        self::assertFalse(UrlKit::verifySignature('not a url at all'));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', UrlKit::generateToken());
    }

    public function testSigningWithoutConfiguredKeyThrows(): void
    {
        UrlKit::useServices(null);

        $this->expectException(URLException::class);
        UrlKit::generateSignedURL('https://example.com/');
    }
}
