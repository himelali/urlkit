# Himelali URLKit

[![CI](https://github.com/himelali/urlkit/actions/workflows/ci.yml/badge.svg)](https://github.com/himelali/urlkit/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/himelali/urlkit)](https://packagist.org/packages/himelali/urlkit)
[![PHP version](https://img.shields.io/packagist/dependency-v/himelali/urlkit/php)](https://packagist.org/packages/himelali/urlkit)
[![License](https://img.shields.io/packagist/l/himelali/urlkit)](LICENSE)

A modern, powerful and framework-independent PHP URL management toolkit with Static and Fluent APIs.

```php
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;

UrlKit::normalize('HTTPS://Example.COM:443/products?id=10'); // => 'https://example.com/products?id=10'

UrlKitBuilder::make('https://example.com/products?page=1&sort=latest')
    ->withHost('shop.example.com')
    ->setQuery('page', 2)
    ->withoutQuery(['sort'])
    ->toString(); // => 'https://shop.example.com/products?page=2'
```

Himelali URLKit parses URLs strictly (RFC 3986), never repairs malformed input silently, keeps
every value object immutable, and treats security as a first-class concern: SSRF and open-redirect
protection, safe link sanitization and tamper-proof signed URLs.

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Static API](#static-api) and [Fluent API](#fluent-api)
- [Query](#query-management), [path](#path-management) and [domain](#domain-management) management
- [Normalization](#normalization), [encoding](#encoding) and [validation](#validation)
- [Security](#security) and [signed URLs](#signed-urls)
- [Templates](#templates) and [collections](#collections)
- [Laravel](#laravel) and [Symfony](#symfony)
- [Exceptions](#exceptions), [testing](#testing), [contributing](#contributing), [license](#license)

## Features

- **Two consistent APIs.** A static `UrlKit` class and an immutable, fluent `UrlKitBuilder`. Both use
  the same services, so they always agree.
- **Strict, lossless parsing.** RFC 3986 with IPv4/IPv6, credentials, Unicode (IRI) and
  internationalized domains. Parsed URLs round-trip exactly.
- **Query management** with WHATWG semantics (`addQuery` appends, `setQuery` replaces), repeated
  keys, and nested PHP-style parameters, without `parse_str()` key mangling.
- **Path management.** Segments, file names, dot-segment removal and slash control.
- **Domains.** Hostname, registrable domain, subdomain and public suffix from the bundled Public
  Suffix List; punycode conversion; IP classification.
- **Two-tier normalization.** A safe `normalize()` and an SEO-oriented `canonicalize()`. Neither
  sorts the query unless asked.
- **Comparison.** Exact `equals()` vs normalized `equivalent()`, wildcard `matches()` and `diff()`.
- **Security.** Default-deny policies, SSRF checks with DNS pinning, open-redirect protection,
  link sanitization and HMAC-SHA256 signed and expiring URLs.
- **Extras.** RFC 6570 URI templates, slugs, UTM and hreflang helpers, asset and CDN URLs,
  `mailto:`/`tel:`/deep links, URL extraction from text and immutable collections.
- **Integrations.** Plain PHP, Laravel (auto-discovered) and Symfony, plus optional,
  SSRF-safe network diagnostics.
- **No required runtime dependencies.**

## Requirements

- PHP 8.2 or newer
- Optional: `ext-intl` for internationalized domain names and transliterated slugs;
  `ext-mbstring` for Unicode lowercasing in `sanitize()`; `ext-curl` or `guzzlehttp/guzzle` for the
  network diagnostics

Without `ext-intl`, Unicode host conversions throw a clear `URLException` instead of returning a
wrong result. ASCII and punycode hosts work fully.

## Installation

```bash
composer require himelali/urlkit
```

See [installation](docs/installation.md) for framework setup and configuration.

## Quick start

The examples in this README and in `docs/` are executed by the test suite. They assume the
application root `https://example.com` and a current request for
`https://example.com/products?page=2` (see [quick start](docs/quick-start.md)).

```php
UrlKit::current();                       // => 'https://example.com/products'
UrlKit::to('/cart', ['ref' => 'nav']);   // => 'https://example.com/cart?ref=nav'
UrlKit::host('https://shop.example.co.uk/a'); // => 'shop.example.co.uk'
UrlKit::domain('https://shop.example.co.uk/a'); // => 'example.co.uk'
UrlKit::getQuery('https://example.com/products?page=2', 'page'); // => '2'
UrlKit::addQuery('https://example.com/products', ['page' => 2, 'sort' => 'latest']); // => 'https://example.com/products?page=2&sort=latest'
```

## Static API

Every operation is a static method that takes a URL and returns a new URL string (or a value).

```php
UrlKit::withPath('https://example.com/a?x=1', '/my docs');  // => 'https://example.com/my%20docs?x=1'
UrlKit::removeQuery('https://example.com/?a=1&b=2', 'a');   // => 'https://example.com/?b=2'
UrlKit::segments('https://example.com/blog/2026/hello');    // => ['blog', '2026', 'hello']
UrlKit::isValid('https://example.com');                     // => true
UrlKit::isValid('example.com');                             // => false
```

Full reference: [static API](docs/static-api.md).

## Fluent API

`UrlKitBuilder` is immutable: every method returns a new instance.

```php
$original = UrlKitBuilder::make('https://example.com?page=1');
$modified = $original->setQuery('page', 2);

$original->toString(); // => 'https://example.com?page=1'
$modified->toString(); // => 'https://example.com?page=2'
```

Full reference: [fluent API](docs/fluent-api.md).

## Query management

```php
$url = 'https://example.com/search?q=php&tags[]=url&tags[]=kit';

UrlKit::getQueries($url);               // => ['q' => 'php', 'tags' => ['url', 'kit']]
UrlKit::addQuery($url, 'q', 'laravel'); // => 'https://example.com/search?q=php&tags[]=url&tags[]=kit&q=laravel'
UrlKit::setQuery($url, 'q', 'laravel'); // => 'https://example.com/search?q=laravel&tags[]=url&tags[]=kit'
UrlKit::removeQuery($url, 'tags');      // => 'https://example.com/search?q=php'
```

More: [query management](docs/query-management.md).

## Path management

```php
UrlKit::appendPath('https://example.com/api', 'users', '42'); // => 'https://example.com/api/users/42'
UrlKit::replacePath('https://example.com/api/v1/users', 'v1', 'v2'); // => 'https://example.com/api/v2/users'
UrlKit::extension('https://example.com/files/report.PDF');   // => 'PDF'
```

More: [path management](docs/path-management.md).

## Domain management

```php
UrlKit::extractSubdomain('https://shop.eu.example.co.uk');  // => 'shop.eu'
UrlKit::extractPublicSuffix('https://shop.eu.example.co.uk'); // => 'co.uk'
UrlKit::toPunycode('bücher.de');                            // => 'xn--bcher-kva.de'
UrlKit::isPrivateIPAddress('http://192.168.1.10/');         // => true
```

More: [domain management](docs/domain-management.md).

## Normalization

```php
UrlKit::normalize('HTTPS://Example.COM:443/a/./b/../c?b=2&a=1');    // => 'https://example.com/a/c?b=2&a=1'
UrlKit::canonicalize('https://example.com/a?utm_source=x&id=1#top'); // => 'https://example.com/a?id=1'
```

More: [normalization](docs/normalization.md).

## Encoding

```php
UrlKit::encodePath('/my files/report.pdf'); // => '/my%20files/report.pdf'
UrlKit::encodePath('/already%20encoded');   // => '/already%20encoded'
UrlKit::rawEncode('a b&c');                 // => 'a%20b%26c'
```

More: [encoding](docs/encoding.md).

## Validation

Syntax validation is not security validation:

```php
UrlKit::isValid('javascript:alert(1)');    // => true
UrlKit::isSafeURL('javascript:alert(1)');  // => false
```

More: [validation](docs/validation.md).

## Security

```php
UrlKit::isSafeURL('http://169.254.169.254/latest/meta-data/'); // => false
UrlKit::isSafeRedirect('//evil.com');                          // => false
UrlKit::safeRedirect('https://evil.com/phish', '/dashboard');  // => '/dashboard'
UrlKit::sanitizeURL("java\tscript:alert(1)", '#');             // => '#'
```

URLKit separates syntax checks, policy checks and (explicit) DNS checks, and documents what
validation cannot guarantee. Read [security](docs/security.md) before using URLs that your server
fetches.

## Signed URLs

```php
$link = UrlKit::temporary('https://example.com/download/report.pdf', 3600);

UrlKit::verifySignature($link);                                  // => true
UrlKit::verifySignature(str_replace('report', 'secret', $link)); // => false
```

Configure a signing key of at least 32 bytes; see [security](docs/security.md#signed-and-temporary-urls).

## Templates

```php
UrlKit::expand('https://api.example.com/users/{id}{?page,sort}', ['id' => 42, 'page' => 2]); // => 'https://api.example.com/users/42?page=2'
UrlKit::interpolate('/users/:id/posts/:slug', ['id' => 42, 'slug' => 'hello']);              // => '/users/42/posts/hello'
```

More: [templates](docs/templates.md).

## Collections

```php
$urls = UrlKit::extract('Docs at https://example.com/docs, blog at https://blog.example.org.');

$urls->toArray();  // => ['https://example.com/docs', 'https://blog.example.org']
$urls->domains();  // => ['example.com', 'example.org']
```

More: [collections](docs/collections.md), [examples](docs/examples.md) and
[helpers](docs/helpers.md) (slugs, SEO, assets, protocol links).

## Laravel

Install the package; the service provider and a global `UrlKit` alias are auto-discovered. The
class is named `UrlKit` so it never clashes with Laravel's own `URL` facade: both can be used in the
same file. See [Laravel](docs/laravel.md).

## Symfony

Wire `SymfonyURLResolver` to the request stack. See [Symfony](docs/symfony.md).

## Exceptions

Every exception extends `Himelali\URLKit\Exceptions\URLException`:

```php
UrlKit::parseOrFail('https://exa mple.com'); // throws InvalidURLException
UrlKit::parse('https://exa mple.com');       // => null
```

More: [exceptions](docs/exceptions.md).

## Testing

```bash
composer test           # PHPUnit
composer analyse        # PHPStan, level max
composer format:check   # PHP-CS-Fixer
composer lint           # PSR-12 (PHP_CodeSniffer)
composer check          # all of the above
```

The suite includes RFC 3986 and RFC 6570 example tables, property-based tests, security payload
tests, framework integration tests, and tests that execute every example in the documentation.
CI runs it on PHP 8.2 to 8.5, with the lowest and highest allowed dependencies, without `ext-intl`,
on Windows, against Symfony 6.4 LTS, and with a 95% line-coverage gate.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security issues privately as described in
[SECURITY.md](SECURITY.md), not in public issues. Release history: [CHANGELOG.md](CHANGELOG.md).

## License

Himelali URLKit is open-source software licensed under the [MIT license](LICENSE).

It bundles a snapshot of the [Public Suffix List](https://publicsuffix.org/) in `resources/`,
which is subject to the Mozilla Public License 2.0.

Created by [Md. Himel Ali](https://himelali.com).
