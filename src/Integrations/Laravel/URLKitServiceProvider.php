<?php

declare(strict_types=1);

namespace Himelali\URLKit\Integrations\Laravel;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel integration (auto-discovered). Registers Config, Services and LaravelURLResolver in the
 * container and points the static UrlKit API at them.
 *
 * The class is named UrlKit, not URL, so it never clashes with Laravel's own URL facade. Package
 * discovery also registers a global "UrlKit" alias (composer.json, extra.laravel.aliases).
 */
final class URLKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(self::configPath(), 'urlkit');

        $this->app->singleton(
            URLResolverInterface::class,
            static fn (Application $app): URLResolverInterface => new LaravelURLResolver($app),
        );
        $this->app->singleton(Config::class, static fn (Application $app): Config => self::config($app));
        $this->app->singleton(Services::class, static fn (Application $app): Services => Services::create(
            $app->make(Config::class),
            $app->make(URLResolverInterface::class),
        ));
    }

    /**
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        UrlKit::useServices($this->app->make(Services::class));

        if ($this->app->runningInConsole()) {
            $this->publishes([self::configPath() => $this->app->configPath('urlkit.php')], 'urlkit-config');
        }
    }

    private static function configPath(): string
    {
        return dirname(__DIR__, 3) . '/config/urlkit.php';
    }

    /**
     * @throws URLException|BindingResolutionException for invalid configuration
     */
    private static function config(Application $app): Config
    {
        $repository = $app->make('config');
        $options = $repository instanceof Repository ? $repository->get('urlkit', []) : [];

        if (!is_array($options)) {
            throw URLException::invalidArgument('The "urlkit" configuration must be an array.');
        }

        if (($options['public_path'] ?? null) === null) {
            $options['public_path'] = $app->publicPath();
        }

        return Config::fromArray($options);
    }
}
