<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\AssetManager;
use Himelali\URLKit\Managers\ProtocolManager;
use Himelali\URLKit\Managers\TrackingManager;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProtocolAssetTrackingTest extends TestCase
{
    // ---------------------------------------------------------------- ProtocolManager

    public function testMailto(): void
    {
        $p = new ProtocolManager();

        self::assertSame('mailto:john@example.com', $p->mailto('john@example.com'));
        self::assertSame(
            'mailto:a@example.com,b+tag@example.com?cc=c%40example.com'
            . '&subject=Hello%20there%21&body=Line%201%0D%0ALine%202',
            str_replace(
                '%2B',
                '+',
                $p->mailto(['a@example.com', 'b+tag@example.com'], 'Hello there!', "Line 1\nLine 2", 'c@example.com'),
            ),
        );
        self::assertSame('mailto:?subject=Hi', $p->mailto([], 'Hi'));
        self::assertSame(
            'mailto:a@example.com?bcc=x%40example.com%2Cy%40example.com',
            $p->mailto('a@example.com', bcc: ['x@example.com', 'y@example.com']),
        );
        self::assertNotNull(URLComponents::fromString($p->mailto('a@example.com', 'Subject & more', 'Body?#')));
    }

    public function testMailtoRejectsInvalidAddresses(): void
    {
        $this->expectException(URLException::class);

        (new ProtocolManager())->mailto("evil@example.com\r\nBcc: victim@example.com");
    }

    public function testTelSmsWhatsappTelegram(): void
    {
        $p = new ProtocolManager();

        self::assertSame('tel:+15551234567', $p->tel('+1 (555) 123-4567'));
        self::assertSame('tel:+15551234567;ext=89', $p->tel('+1.555.123.4567', '89'));
        self::assertSame('sms:+15551234567?body=Hi%20there', $p->sms('+1 555 123 4567', 'Hi there'));
        self::assertSame('sms:5551234', $p->sms('555-1234'));
        self::assertSame('https://wa.me/8801712345678?text=Hello%21', $p->whatsapp('+880 1712-345678', 'Hello!'));
        self::assertSame('https://wa.me/8801712345678', $p->whatsapp('8801712345678'));
        self::assertSame('https://t.me/himelali_dev', $p->telegram('@himelali_dev'));
    }

    /**
     * @return iterable<string, array{callable(ProtocolManager): string}>
     */
    public static function invalidProtocolInput(): iterable
    {
        yield 'tel letters' => [static fn (ProtocolManager $p): string => $p->tel('call-me')];
        yield 'tel too short' => [static fn (ProtocolManager $p): string => $p->tel('12')];
        yield 'tel injection' => [static fn (ProtocolManager $p): string => $p->tel('+1555;phone-context=evil')];
        yield 'tel bad extension' => [static fn (ProtocolManager $p): string => $p->tel('+15551234567', 'x1')];
        yield 'sms invalid' => [static fn (ProtocolManager $p): string => $p->sms('abc')];
        yield 'whatsapp invalid' => [static fn (ProtocolManager $p): string => $p->whatsapp('++1')];
        yield 'telegram too short' => [static fn (ProtocolManager $p): string => $p->telegram('abc')];
        yield 'telegram starts with digit' => [static fn (ProtocolManager $p): string => $p->telegram('1abcde')];
        yield 'telegram path injection' => [static fn (ProtocolManager $p): string => $p->telegram('abcde/../x')];
        yield 'mailto empty cc list item' => [
            static fn (ProtocolManager $p): string => $p->mailto('a@example.com', cc: ['not an email']),
        ];
    }

    /**
     * @param callable(ProtocolManager): string $call
     */
    #[DataProvider('invalidProtocolInput')]
    public function testInvalidProtocolInputThrows(callable $call): void
    {
        $this->expectException(URLException::class);

        $call(new ProtocolManager());
    }

    public function testFtpAndWebsockets(): void
    {
        $p = new ProtocolManager();

        self::assertSame('ftp://files.example.com/pub/a%20b.txt', $p->ftp('files.example.com', 'pub/a b.txt'));
        self::assertSame(
            'ftp://user:p%40ss@files.example.com:2121/',
            $p->ftp('files.example.com', '/', 'user', 'p@ss', 2121),
        );
        self::assertSame('ws://example.com:8080/chat', $p->websocket('example.com:8080', 'chat'));
        self::assertSame('wss://example.com/chat?room=1', $p->websocket('https://example.com', '/chat', ['room' => 1]));
        self::assertSame('ws://example.com/socket', $p->websocket('http://example.com/socket'));
        self::assertSame('wss://example.com/socket', $p->websocket('http://example.com/socket', secure: true));
        self::assertSame('wss://example.com/live', $p->secureWebsocket('example.com', 'live'));
        self::assertSame('wss://example.com/live', $p->secureWebsocket('ws://example.com/live'));
    }

    public function testWebsocketRejectsOtherSchemes(): void
    {
        $this->expectException(InvalidSchemeException::class);

        (new ProtocolManager())->websocket('ftp://example.com');
    }

    public function testDeepLinks(): void
    {
        $p = new ProtocolManager();

        self::assertSame('myapp://product/42?ref=mail', $p->deepLink('myapp', 'product/42', ['ref' => 'mail']));
        self::assertSame('myapp://product/my%20item', $p->deepLink('MyApp', '/product/my item'));
        self::assertSame('com.example.app://', $p->deepLink('com.example.app'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousDeepLinkSchemes(): iterable
    {
        $schemes = [
            'javascript',
            'JavaScript',
            'vbscript',
            'data',
            'file',
            'about',
            'blob',
            'view-source',
            '1bad',
            'a b',
        ];
        foreach ($schemes as $scheme) {
            yield $scheme => [$scheme];
        }
    }

    #[DataProvider('dangerousDeepLinkSchemes')]
    public function testDeepLinkRejectsDangerousSchemes(string $scheme): void
    {
        $this->expectException(InvalidSchemeException::class);

        (new ProtocolManager())->deepLink($scheme, 'alert(1)');
    }

    // ---------------------------------------------------------------- AssetManager

    public function testAssetsAgainstTheRoot(): void
    {
        $a = new AssetManager();
        $root = 'https://example.com/app';

        self::assertSame('https://example.com/app/css/app.css', $a->asset('css/app.css', $root));
        self::assertSame('https://example.com/app/css/app.css?v=1', $a->asset('/css/app.css?v=1', $root));
        self::assertSame('http://example.com/app/x.js', $a->asset('x.js', $root, secure: false));
        self::assertSame('https://example.com/app/x.js', $a->secureAsset('x.js', 'http://example.com/app'));
        self::assertSame(
            'https://other.cdn/lib.js',
            $a->asset('https://other.cdn/lib.js', $root),
            'Absolute URLs are kept.',
        );
        self::assertSame('https://example.com/app/images/logo.png', $a->image('logo.png', $root));
        self::assertSame('https://example.com/app/media/intro.mp4', $a->media('/intro.mp4', $root));
        self::assertSame('https://example.com/app/files/terms.pdf', $a->file('terms.pdf', $root));
        self::assertSame('https://example.com/app/storage/avatars/1.jpg', $a->storage('avatars/1.jpg', $root));
        self::assertSame('https://example.com/app/robots.txt', $a->public('robots.txt', $root));
        self::assertSame('https://example.com/app/my%20file.pdf', $a->asset('my file.pdf', $root));
    }

    public function testConfiguredBases(): void
    {
        $a = new AssetManager(
            assetUrl: 'https://assets.example.com',
            cdnUrl: 'https://cdn.example.net/v2',
            storageUrl: 'https://files.example.com',
            directories: ['image' => 'img', 'media' => '', 'file' => 'docs/'],
        );

        self::assertSame('https://assets.example.com/app.css', $a->asset('app.css'));
        self::assertSame('https://cdn.example.net/v2/app.css', $a->cdn('app.css'));
        self::assertSame('https://files.example.com/a.jpg', $a->storage('a.jpg'));
        self::assertSame('https://assets.example.com/img/logo.png', $a->image('logo.png'));
        self::assertSame('https://assets.example.com/intro.mp4', $a->media('intro.mp4'));
        self::assertSame('https://assets.example.com/docs/terms.pdf', $a->file('terms.pdf'));
        self::assertSame(
            'https://example.com/robots.txt',
            $a->public('robots.txt', 'https://example.com'),
            'public() always uses the root.',
        );
        self::assertSame(
            'https://assets.example.com/storage/x',
            (new AssetManager(assetUrl: 'https://assets.example.com'))->storage('x'),
        );
        self::assertSame(
            'https://assets.example.com/x',
            (new AssetManager(assetUrl: 'https://assets.example.com'))->cdn('x'),
            'cdn() falls back to the asset base.',
        );
    }

    public function testAssetWithoutAnyBaseThrows(): void
    {
        $this->expectException(URLException::class);

        (new AssetManager())->asset('app.css');
    }

    public function testVersionedAndCacheBuster(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'urlkit-assets-' . bin2hex(random_bytes(4));
        mkdir($dir . DIRECTORY_SEPARATOR . 'css', recursive: true);
        file_put_contents($dir . '/css/app.css', 'body{}');
        touch($dir . '/css/app.css', 1_700_000_000);

        try {
            $a = new AssetManager(publicPath: $dir);

            self::assertSame(
                'https://example.com/css/app.css?v=1700000000',
                $a->versioned('css/app.css', null, 'https://example.com'),
            );
            self::assertSame(
                'https://example.com/css/app.css?v=abc',
                $a->versioned('/css/app.css', 'abc', 'https://example.com'),
            );
            self::assertSame(
                'https://example.com/css/app.css?ver=7',
                $a->versioned('css/app.css', 7, 'https://example.com', 'ver'),
            );
            self::assertSame(
                'https://example.com/a.js?x=1&v=42',
                $a->withCacheBuster('https://example.com/a.js?x=1', 42),
            );
            self::assertMatchesRegularExpression('/\?v=\d{10}$/', $a->withCacheBuster('https://example.com/a.js'));

            foreach (['../outside.txt', 'css/../../outside.txt', '/../../etc/passwd', 'missing.css', 'css'] as $path) {
                try {
                    $a->versioned($path, null, 'https://example.com');
                    self::fail('Expected an exception for ' . $path);
                } catch (URLException) {
                    self::assertTrue(true);
                }
            }
        } finally {
            unlink($dir . '/css/app.css');
            rmdir($dir . '/css');
            rmdir($dir);
        }
    }

    public function testVersionedNeedsPublicPathOrVersion(): void
    {
        $this->expectException(URLException::class);

        (new AssetManager())->versioned('app.css', null, 'https://example.com');
    }

    // ---------------------------------------------------------------- TrackingManager

    public function testUtm(): void
    {
        $t = new TrackingManager();
        $url = $t->addUTM('https://example.com/p?id=1', 'newsletter', 'email', 'spring sale');

        self::assertSame(
            'https://example.com/p?id=1&utm_source=newsletter&utm_medium=email&utm_campaign=spring%20sale',
            $url->toString(),
        );
        self::assertSame(
            ['source' => 'newsletter', 'medium' => 'email', 'campaign' => 'spring sale'],
            $t->getUTM($url),
        );
        self::assertSame('https://example.com/p?id=1', $t->removeUTM($url)->toString());
        self::assertSame(
            'https://example.com/?utm_source=b',
            $t->addUTM('https://example.com/?utm_source=a', source: 'b')->toString(),
            'Existing values are replaced.',
        );
        self::assertSame(['source' => 'x'], $t->getUTM('https://example.com/?UTM_Source=x'));
    }

    public function testAddUtmNeedsAValue(): void
    {
        $this->expectException(URLException::class);

        (new TrackingManager())->addUTM('https://example.com/');
    }

    public function testTracking(): void
    {
        $t = new TrackingManager();
        $url = 'https://example.com/?id=1&gclid=abc&utm_medium=cpc&fbclid=x';

        self::assertSame(['gclid' => 'abc', 'utm_medium' => 'cpc', 'fbclid' => 'x'], $t->getTracking($url));
        self::assertSame('https://example.com/?id=1', $t->stripTracking($url)->toString());
        self::assertSame(
            'https://example.com/?id=1&gclid=abc&utm_medium=cpc',
            $t->stripTracking($url, ['fbclid'])->toString(),
        );
        self::assertSame(
            'https://example.com/?id=1&ref=partner',
            $t->addTracking('https://example.com/?id=1', ['ref' => 'partner'])->toString(),
        );
    }

    public function testCanonicalAndOpenGraph(): void
    {
        $t = new TrackingManager();

        self::assertSame(
            'https://example.com/a?id=1',
            $t->canonicalUrl('HTTPS://Example.com:443/a?id=1&utm_source=x#frag')->toString(),
        );
        self::assertSame(
            'https://example.com/blog/post',
            $t->canonicalUrl('/blog/post', 'https://example.com/app/')->toString(),
        );
        self::assertSame(
            'https://example.com/?a=1&b=2',
            $t->canonicalUrl('https://example.com/?b=2&a=1', sortQuery: true)->toString(),
        );
        self::assertSame('https://example.com/a', $t->openGraphUrl('https://example.com/a#x')->toString());
    }

    public function testCanonicalUrlOfRelativeInputNeedsBase(): void
    {
        $this->expectException(URLException::class);

        (new TrackingManager())->canonicalUrl('/a');
    }

    public function testOpenGraphRequiresWebScheme(): void
    {
        $this->expectException(URLException::class);

        (new TrackingManager())->openGraphUrl('ftp://example.com/a');
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>, string}>
     */
    public static function alternates(): iterable
    {
        yield 'path prefix' => ['https://example.com/about', 'bn', 'path', [], 'https://example.com/bn/about'];
        yield 'path replaces known locale' => [
            'https://example.com/en/about',
            'bn',
            'path',
            ['en', 'bn'],
            'https://example.com/bn/about',
        ];
        yield 'path keeps unknown first segment' => [
            'https://example.com/blog/x',
            'bn',
            'path',
            ['en'],
            'https://example.com/bn/blog/x',
        ];
        yield 'path root' => ['https://example.com/', 'fr', 'path', [], 'https://example.com/fr/'];
        yield 'path empty' => ['https://example.com', 'fr', 'path', [], 'https://example.com/fr'];
        yield 'path keeps query' => ['https://example.com/a?x=1', 'de', 'path', [], 'https://example.com/de/a?x=1'];
        yield 'query' => ['https://example.com/a?lang=en', 'pt-BR', 'query', [], 'https://example.com/a?lang=pt-BR'];
        yield 'subdomain' => ['https://example.com/a', 'bn', 'subdomain', [], 'https://bn.example.com/a'];
        yield 'subdomain replaces www' => [
            'https://www.example.com/a',
            'bn',
            'subdomain',
            [],
            'https://bn.example.com/a',
        ];
        yield 'subdomain replaces locale' => [
            'https://en.example.com/a',
            'bn',
            'subdomain',
            ['en', 'bn'],
            'https://bn.example.com/a',
        ];
    }

    /**
     * @param list<string> $locales
     */
    #[DataProvider('alternates')]
    public function testAlternateUrl(
        string $url,
        string $locale,
        string $strategy,
        array $locales,
        string $expected,
    ): void {
        self::assertSame(
            $expected,
            (new TrackingManager())->alternateUrl($url, $locale, $strategy, $locales)->toString(),
        );
    }

    public function testAlternateUrlCustomQueryParameter(): void
    {
        self::assertSame(
            'https://example.com/?hl=ja',
            (new TrackingManager())->alternateUrl('https://example.com/', 'ja', 'query', parameter: 'hl')->toString(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidAlternates(): iterable
    {
        yield 'bad locale' => ['english!', 'path'];
        yield 'path injection' => ['en/../admin', 'path'];
        yield 'bad strategy' => ['en', 'cookie'];
    }

    #[DataProvider('invalidAlternates')]
    public function testInvalidAlternates(string $locale, string $strategy): void
    {
        $this->expectException(URLException::class);

        (new TrackingManager())->alternateUrl('https://example.com/', $locale, $strategy);
    }

    public function testSubdomainStrategyNeedsHost(): void
    {
        $this->expectException(URLException::class);

        (new TrackingManager())->alternateUrl('/relative', 'en', 'subdomain');
    }

    public function testHreflang(): void
    {
        $t = new TrackingManager();

        self::assertSame(
            [
                'en' => 'https://example.com/en/about',
                'bn' => 'https://example.com/bn/about',
                'pt-BR' => 'https://example.com/pt_BR/about',
                'x-default' => 'https://example.com/en/about',
            ],
            $t->hreflang('https://example.com/en/about', ['en', 'bn', 'pt_BR'], 'path', 'en'),
        );
        self::assertSame(
            ['en' => 'https://example.com/?lang=en', 'x-default' => 'https://example.com/'],
            $t->hreflang('https://example.com/', ['en'], 'query'),
        );
    }
}
