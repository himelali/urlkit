# Quick start

```php
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
```

## The example environment

Every example in this documentation is executed by the test suite, in this environment:

- the application root is `https://example.com`;
- the current request is `GET https://example.com/products?page=2`, with the Referer
  `https://www.google.com/search?q=urlkit`;
- a signing key is configured;
- DNS and HTTP are simulated, so no example touches the network.

```php
UrlKit::root();     // => 'https://example.com'
UrlKit::current();  // => 'https://example.com/products'
UrlKit::full();     // => 'https://example.com/products?page=2'
UrlKit::previous(); // => 'https://www.google.com/search?q=urlkit'
```

## Two APIs, one implementation

The static API takes a URL and returns a new URL string:

```php
UrlKit::setQuery('https://example.com/products?page=1', 'page', 2); // => 'https://example.com/products?page=2'
```

The fluent API wraps a URL in an immutable builder:

```php
UrlKitBuilder::make('https://example.com/products?page=1')
    ->setQuery('page', 2)
    ->appendPath('featured')
    ->toString(); // => 'https://example.com/products/featured?page=2'

UrlKit::make('https://example.com/a')->withFragment('top')->toString(); // => 'https://example.com/a#top'
```

Both call the same services, so the same operation always gives the same result.

## Reading URLs

```php
$url = 'https://user@shop.example.co.uk:8443/catalog/item.pdf?ref=mail#reviews';

UrlKit::scheme($url);     // => 'https'
UrlKit::host($url);       // => 'shop.example.co.uk'
UrlKit::port($url);       // => 8443
UrlKit::path($url);       // => '/catalog/item.pdf'
UrlKit::query($url);      // => 'ref=mail'
UrlKit::fragment($url);   // => 'reviews'
UrlKit::domain($url);     // => 'example.co.uk'
UrlKit::filename($url);   // => 'item.pdf'
UrlKit::getQuery($url, 'ref'); // => 'mail'
```

## Building URLs

```php
UrlKit::to('/cart');                         // => 'https://example.com/cart'
UrlKit::to('search', ['q' => 'shoes']);      // => 'https://example.com/search?q=shoes'
UrlKit::join('https://api.example.com/v1', 'users', 42); // => 'https://api.example.com/v1/users/42'
UrlKit::build(['scheme' => 'https', 'host' => 'example.com', 'path' => '/a b', 'query' => ['x' => 1]]); // => 'https://example.com/a%20b?x=1'
```

## Validating and securing

```php
UrlKit::isValid('https://example.com');     // => true
UrlKit::isSafeURL('http://127.0.0.1/');     // => false
UrlKit::safeRedirect('//evil.com', '/home'); // => '/home'
```

## Strict parsing

URLKit never guesses or repairs:

```php
UrlKit::parse('https://exa mple.com');  // => null
UrlKit::isValid('example.com/path');    // => false
UrlKit::isValidReference('example.com/path'); // => true
UrlKit::host('example.com/path');       // => null
```

`example.com/path` has no scheme, so RFC 3986 reads it as a relative path, not as a host.

## Next steps

- [Static API reference](static-api.md) and [fluent API reference](fluent-api.md)
- [Security](security.md), before using URLs your server fetches or redirects to
