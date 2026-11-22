# Normalization

URLKit normalizes in two clearly separated tiers.

## normalize(): never changes the resource

`UrlKit::normalize()` applies only the transformations RFC 3986 section 6 guarantees do not change
which resource a URL identifies:

- lowercase scheme and host; compressed IPv6;
- remove the default port;
- percent-encoding: uppercase hex digits, decode escaped unreserved characters, encode Unicode
  (IRI) characters;
- remove `.` and `..` segments (absolute paths only);
- an empty path becomes `/` for http, https, ws, wss and ftp.

```php
UrlKit::normalize('HTTPS://Example.COM:443');                     // => 'https://example.com/'
UrlKit::normalize('http://example.com:80/a/./b/../c');            // => 'http://example.com/a/c'
UrlKit::normalize('https://example.com/%7euser/a%2fb');           // => 'https://example.com/~user/a%2Fb'
UrlKit::normalize('https://example.com/ঢাকা?q=café');             // => 'https://example.com/%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE?q=caf%C3%A9'
UrlKit::normalize('http://[2001:DB8:0:0:0:0:0:1]:80/');           // => 'http://[2001:db8::1]/'
```

It never sorts the query, removes the fragment, removes `www.` or changes a trailing slash:

```php
UrlKit::normalize('https://www.example.com/a/?b=2&a=1#Top'); // => 'https://www.example.com/a/?b=2&a=1#Top'
UrlKit::isNormalized('https://example.com/a');               // => true
UrlKit::isNormalized('HTTPS://example.com/');                // => false
```

`normalize()` is idempotent: normalizing a normalized URL changes nothing.

## canonicalize(): for caching keys and SEO

`UrlKit::canonicalize()` (alias `UrlKit::canonical()`) adds opinionated steps:

- punycode (ASCII) host;
- collapse duplicate slashes;
- remove tracking parameters (`utm_*`, `gclid`, `fbclid`, `msclkid`, …);
- remove an empty `?`;
- remove the fragment;
- optionally sort query parameters.

```php
$url = 'HTTPS://Example.COM:443//a//b/./c/?utm_source=x&b=2&fbclid=y&a=1#frag';

UrlKit::canonicalize($url);                  // => 'https://example.com/a/b/c/?b=2&a=1'
UrlKit::canonical($url, sortQuery: true);    // => 'https://example.com/a/b/c/?a=1&b=2'
UrlKit::canonicalize('https://Bücher.de');   // => 'https://xn--bcher-kva.de/'
UrlKit::isCanonical('https://example.com/a?b=1');   // => true
UrlKit::isCanonical('https://example.com/a?b=1#x'); // => false
```

## Individual steps

```php
UrlKit::normalizeScheme('HTTPS://Example.com');              // => 'https://Example.com'
UrlKit::lowercaseHost('HTTPS://Example.com');                // => 'HTTPS://example.com'
UrlKit::removeDefaultPort('https://example.com:443/');       // => 'https://example.com/'
UrlKit::removeDuplicateSlashes('https://example.com//a///b'); // => 'https://example.com/a/b'
UrlKit::normalizeEncoding('https://example.com/%7ea%2f');    // => 'https://example.com/~a%2F'
UrlKit::removeWWW('https://www.example.com/');               // => 'https://example.com/'
UrlKit::addWWW('https://example.com/');                      // => 'https://www.example.com/'
UrlKit::addWWW('http://localhost/');                         // => 'http://localhost/'
UrlKit::removeEmptyQuery('https://example.com/?');           // => 'https://example.com/'
UrlKit::removeEmptyParameters('https://example.com/?a=1&b=&c'); // => 'https://example.com/?a=1'
UrlKit::removeTrackingParameters('https://example.com/?id=1&utm_medium=cpc&gclid=x'); // => 'https://example.com/?id=1'
UrlKit::removeTrackingParameters('https://example.com/?id=1&ref=x', ['ref']); // => 'https://example.com/?id=1'
UrlKit::sortParameters('https://example.com/?b=2&a=1');      // => 'https://example.com/?a=1&b=2'
```

`removeDuplicateSlashes()` and the `www` helpers can change the resource on some servers, which is
why `normalize()` does not apply them.

The tracking-parameter list is configurable with `Config(trackingParameters: [...])`. Names are
case-insensitive, and a trailing `*` matches a prefix.

## Exact equality vs equivalence

```php
UrlKit::equals('https://EXAMPLE.com:443/a', 'https://example.com/a');     // => false
UrlKit::equivalent('https://EXAMPLE.com:443/a', 'https://example.com/a'); // => true
UrlKit::equivalent('https://example.com/?a=1&b=2', 'https://example.com/?b=2&a=1');       // => false
UrlKit::equivalent('https://example.com/?a=1&b=2', 'https://example.com/?b=2&a=1', true); // => true
```
