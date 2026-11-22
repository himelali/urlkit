# Installation

## Requirements

| | |
|---|---|
| PHP | 8.2, 8.3, 8.4 or 8.5 |
| Required extensions | none beyond a standard PHP build (`pcre`, `filter`, `hash`, `random`, `json`) |
| `ext-intl` (optional) | internationalized domain names (Unicode ↔ punycode), transliterated slugs |
| `ext-mbstring` (optional) | Unicode lowercasing in `UrlKit::sanitize()` |
| `ext-curl` or `guzzlehttp/guzzle` (optional) | the network diagnostics (`UrlKit::isReachable()`, …) |

Without `ext-intl`:

- ASCII and punycode hosts work fully, including the Public Suffix List;
- converting a Unicode host throws a `URLException` that names the missing extension, rather than
  returning a wrong result;
- security checks treat Unicode hosts as invalid (fail closed);
- slugs use a built-in map for Latin letters with diacritics.

## Composer

```bash
composer require himelali/urlkit
```

## Plain PHP

The static API works immediately. Request-specific methods (`UrlKit::current()`, `UrlKit::to()`, …) read
`$_SERVER`. In production, configure the application root explicitly, so the client-controlled Host
header is never used to build URLs:

<!-- no-test -->
```php
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;

UrlKit::useServices(Services::create(
    new Config(signingKey: getenv('URLKIT_SIGNING_KEY') ?: null),
    new NativeURLResolver(root: 'https://example.com'),
));
```

Behind a reverse proxy that overwrites the `X-Forwarded-*` headers on every request, pass
`trustForwardedHeaders: true` to `NativeURLResolver`. Never enable it otherwise: those headers are
client-controlled.

## Laravel

The service provider is auto-discovered. Publish the configuration if you want to change it:

```bash
php artisan vendor:publish --tag=urlkit-config
```

See [Laravel](laravel.md).

## Symfony

Register `SymfonyURLResolver` with the request stack. See [Symfony](symfony.md).

## Configuration reference

`Himelali\URLKit\Support\Config` (or `Config::fromArray()` with snake_case keys):

| Option | Default | Purpose |
|---|---|---|
| `trackingParameters` | `utm_*`, `gclid`, `fbclid`, … | removed by `removeTrackingParameters()` and `canonicalize()` |
| `publicSuffixList` | bundled snapshot | path to a custom `.dat` or compiled `.php` list |
| `securityPolicy` | strict defaults | default policy for `isSafeURL()` and friends |
| `dnsResolver` | `NativeDNSResolver` | used by `checkResolved()` only |
| `signingKey` | `null` | key for signed URLs (at least 32 bytes) |
| `previousSigningKeys` | `[]` | still accepted when verifying (key rotation) |
| `assetUrl`, `cdnUrl`, `storageUrl` | `null` | bases for the asset helpers |
| `publicPath` | `null` | filesystem path for `UrlKit::versioned()` |
| `assetDirectories` | `images`, `media`, `files` | used by `UrlKit::image()`, `media()`, `file()` |
| `httpTransport` | `CurlTransport` | transport for the network diagnostics |
| `maxRedirects`, `httpTimeout` | `5`, `5.0` | limits for the network diagnostics |

`Config::fromArray()` rejects unknown keys and wrong types, so a typo cannot silently disable an
option.

```php
Config::fromArray(['signing_kye' => 'x']); // throws URLException
Config::fromArray(['cdn_url' => 'https://cdn.example.net'])->cdnUrl; // => 'https://cdn.example.net'
```

## Updating the Public Suffix List

The bundled list is a snapshot. To refresh it (needs `ext-intl` and network access):

```bash
composer psl:update
```
