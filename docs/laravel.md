# Laravel

Himelali URLKit works in Laravel 12 and 13 without configuration; both are tested in CI. The
service provider is auto-discovered.

```bash
composer require himelali/urlkit
```

## Usage

URLKit's static class is named `UrlKit`, so it never clashes with Laravel's
`Illuminate\Support\Facades\URL` facade. Both work in the same file without import aliases:

<!-- no-test -->
```php
use Himelali\URLKit\UrlKit;
use Illuminate\Support\Facades\URL;

URL::route('cart');                 // Laravel: named routes, signed routes, ...
UrlKit::current();                  // "https://example.com/products/42"
UrlKit::full();                     // with the query string
UrlKit::previous();                 // valid http(s) Referer, else the session's previous URL, else null
UrlKit::root();                     // "https://example.com"
UrlKit::to('/cart', ['ref' => 'nav']);

UrlKit::make(UrlKit::full())->withoutQuery(['page'])->toString();
```

The request-specific methods use Laravel's URL generator, so these are honored:

- trusted proxies and trusted hosts;
- Laravel's `URL::forceRootUrl()` and `URL::forceScheme()`. In Laravel, a forced root keeps the request's
  scheme unless `forceScheme()` is also used.

The `url` and `request` services are resolved on every call, so the integration works under
Laravel Octane.

### Global alias

Package discovery also registers a global `UrlKit` alias, so no import is needed in Blade views
and route files:

<!-- no-test -->
```blade
<link rel="canonical" href="{{ UrlKit::canonicalUrl() }}">
<a href="{{ UrlKit::setQuery(UrlKit::full(), 'page', $page + 1) }}">Next</a>
```

If you disabled discovery for this package (`dont-discover`), register the provider and the alias
yourself:

<!-- no-test -->
```php
// bootstrap/providers.php
return [
    Himelali\URLKit\Integrations\Laravel\URLKitServiceProvider::class,
];

// config/app.php
'aliases' => Illuminate\Support\Facades\Facade::defaultAliases()->merge([
    'UrlKit' => Himelali\URLKit\UrlKit::class,
])->toArray(),
```

Values that are not a valid absolute http(s) URL with a host (for example a rejected Host header)
are returned as `null`, never as a malformed URL.

## Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=urlkit-config
```

The defaults come from environment variables:

```dotenv
URLKIT_SIGNING_KEY=...            # at least 32 bytes; required for signed URLs
URLKIT_PREVIOUS_SIGNING_KEYS=     # comma-separated, for key rotation
URLKIT_ASSET_URL=                 # falls back to ASSET_URL, then the application URL
URLKIT_CDN_URL=
URLKIT_STORAGE_URL=               # default: <asset base>/storage
```

Generate a signing key:

```bash
php -r "require 'vendor/autoload.php'; echo Himelali\URLKit\Managers\SignatureManager::generateKey(), PHP_EOL;"
```

`config/urlkit.php` also holds the default security policy (see [security](security.md)), the
tracking parameters, the asset directories and the network-diagnostics limits. Every option is
validated when the application boots: an unknown key such as `signing_kye` throws instead of being
ignored. `public_path` defaults to Laravel's `public_path()`.

## Container

The provider registers singletons you can inject:

| Abstract | Concrete |
|---|---|
| `Himelali\URLKit\Contracts\URLResolverInterface` | `Integrations\Laravel\LaravelURLResolver` |
| `Himelali\URLKit\Support\Config` | built from `config('urlkit')` |
| `Himelali\URLKit\Support\Services` | the services used by `UrlKit::` and `UrlKitBuilder` |

<!-- no-test -->
```php
public function __construct(private Services $urls) {}

$this->urls->security->isSafeRedirect($next, $request->root());
```

## Redirects from user input

<!-- no-test -->
```php
public function login(Request $request)
{
    // ...
    return redirect(UrlKit::safeRedirect($request->input('next', '/'), '/dashboard'));
}
```

`safeRedirect()` accepts host-less references and URLs on the application host (and any hosts you
pass), and refuses `//evil.com`, `/\evil.com`, `https://app.com@evil.com` and similar payloads.
