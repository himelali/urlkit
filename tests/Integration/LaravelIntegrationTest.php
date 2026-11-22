<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Integrations\Laravel\LaravelURLResolver;
use Himelali\URLKit\Integrations\Laravel\URLKitServiceProvider;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Orchestra\Testbench\TestCase;

final class LaravelIntegrationTest extends TestCase
{
    private const KEY = 'laravel-key-0123456789-abcdefghijklmnopqrstuvwxyz';

    /**
     * @param Application $app
     *
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [URLKitServiceProvider::class];
    }

    /**
     * The aliases package discovery registers, read from composer.json itself.
     *
     * @param Application $app
     *
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($composer);
        $aliases = $composer['extra']['laravel']['aliases'] ?? null;
        self::assertIsArray($aliases);

        /** @var array<string, class-string> $aliases */
        return $aliases;
    }

    public function testGlobalUrlKitAliasCoexistsWithLaravelsUrlFacade(): void
    {
        self::assertSame(['UrlKit' => UrlKit::class], $this->getPackageAliases($this->app));

        // The alias resolves lazily through Laravel's AliasLoader.
        self::assertTrue(class_exists('UrlKit'));
        self::assertSame(UrlKit::class, (new \ReflectionClass('UrlKit'))->getName());

        // Laravel's own global URL alias is untouched.
        self::assertTrue(class_exists('URL'));
        self::assertSame(URL::class, (new \ReflectionClass('URL'))->getName());

        // Both work side by side and agree (outside a request, Laravel's root is the default request).
        self::assertSame('http://localhost/cart', URL::to('/cart'));
        self::assertSame(URL::to('/cart'), UrlKit::to('/cart'));
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://example.com');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('urlkit.signing_key', self::KEY);
        $app['config']->set('urlkit.cdn_url', 'https://cdn.example.net');
        $app['config']->set('urlkit.security.allowed_ports', [443]);
    }

    /**
     * @param \Illuminate\Routing\Router $router
     */
    protected function defineRoutes($router): void
    {
        $router->get('/products/{id}', static fn (): array => [
            'current' => UrlKit::current(),
            'full' => UrlKit::full(),
            'previous' => UrlKit::previous(),
            'root' => UrlKit::root(),
            'to' => UrlKit::to('/cart', ['ref' => 'nav']),
        ]);

        // Renders the Blade example from docs/laravel.md. Compiled views have no namespace or
        // imports, so UrlKit:: resolves only through the global alias.
        $router->get('/blade', static function (): string {
            preg_match(
                '/^```blade\n(.*?)^```/ms',
                (string) file_get_contents(dirname(__DIR__, 2) . '/docs/laravel.md'),
                $m,
            );

            return Blade::render($m[1] ?? 'docs/laravel.md has no blade block', ['page' => 2]);
        });
    }

    public function testDocumentedBladeExampleUsesTheGlobalAlias(): void
    {
        $this->get('/blade?page=2&utm_source=mail')->assertOk()->assertContent(
            "<link rel=\"canonical\" href=\"http://localhost/blade?page=2\">\n"
            . "<a href=\"http://localhost/blade?page=3&amp;utm_source=mail\">Next</a>\n",
        );
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
        parent::tearDown();
    }

    public function testServicesAreRegistered(): void
    {
        self::assertInstanceOf(LaravelURLResolver::class, $this->app->make(URLResolverInterface::class));
        self::assertInstanceOf(Config::class, $this->app->make(Config::class));
        self::assertSame($this->app->make(Services::class), $this->app->make(Services::class), 'Singleton.');
        self::assertSame(
            $this->app->make(Services::class),
            UrlKit::services(),
            'The static API uses the container services.',
        );
    }

    public function testStaticApiSeesTheCurrentRequest(): void
    {
        $response = $this->get('/products/42?b=2&a=1', ['Referer' => 'https://google.com/search?q=x']);

        $response->assertOk();
        $response->assertExactJson([
            'current' => 'http://localhost/products/42',
            'full' => 'http://localhost/products/42?a=1&b=2',
            'previous' => 'https://google.com/search?q=x',
            'root' => 'http://localhost',
            'to' => 'http://localhost/cart?ref=nav',
        ]);
    }

    public function testInvalidRefererIsIgnored(): void
    {
        $this->get('/products/1', ['Referer' => 'javascript:alert(1)'])->assertJsonPath('previous', null);
    }

    public function testForcedRootUrlAndSchemeAreHonored(): void
    {
        // Laravel keeps the request scheme for a forced root unless forceScheme() is used too.
        URL::forceRootUrl('https://shop.example.com');
        URL::forceScheme('https');

        $this->get('/products/7')->assertJsonPath(
            'root',
            'https://shop.example.com',
        )->assertJsonPath('to', 'https://shop.example.com/cart?ref=nav');
    }

    public function testConfigurationIsApplied(): void
    {
        $config = $this->app->make(Config::class);

        self::assertSame(self::KEY, $config->signingKey);
        self::assertSame('https://cdn.example.net', $config->cdnUrl);
        self::assertSame([443], $config->securityPolicy->allowedPorts);
        self::assertSame($this->app->publicPath(), $config->publicPath, 'public_path defaults to public_path().');
        self::assertSame('https://cdn.example.net/app.js', UrlKit::cdn('app.js'));
        self::assertFalse(UrlKit::isSafeURL('https://example.com:8443/'), 'Security config from urlkit.php.');
        self::assertTrue(
            UrlKit::verifySignature(UrlKit::generateSignedURL('https://example.com/a')),
            'Signing key from config.',
        );
    }

    public function testResolverOutsideARequestUsesTheConfiguredAppUrl(): void
    {
        $resolver = new LaravelURLResolver($this->app);

        self::assertSame('http://localhost', $resolver->root());
        self::assertNull($resolver->previous());
    }

    public function testResolverWithoutBindingsReturnsNull(): void
    {
        $resolver = new LaravelURLResolver(new \Illuminate\Container\Container());

        self::assertNull($resolver->current());
        self::assertNull($resolver->full());
        self::assertNull($resolver->previous());
        self::assertNull($resolver->root());
    }

    public function testSessionPreviousUrlIsUsedWithoutReferer(): void
    {
        Route::get('/prev', static fn (): array => ['previous' => UrlKit::previous()])->middleware('web');

        $this->withSession(['_previous' => ['url' => 'https://example.com/came-from']])
            ->get('/prev')
            ->assertJsonPath('previous', 'https://example.com/came-from');
    }

    public function testConfigIsPublishable(): void
    {
        $paths = URLKitServiceProvider::pathsToPublish(URLKitServiceProvider::class, 'urlkit-config');

        self::assertCount(1, $paths);
        self::assertFileExists((string) array_key_first($paths));
        self::assertStringEndsWith('urlkit.php', (string) array_values($paths)[0]);
    }
}
