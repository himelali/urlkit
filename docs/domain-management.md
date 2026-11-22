# Domain management

## Terminology

For `https://shop.eu.example.co.uk/`:

| Term | Value | Method |
|---|---|---|
| host (as written) | `shop.eu.example.co.uk` | `UrlKit::host()` |
| hostname (normalized) | `shop.eu.example.co.uk` | `UrlKit::hostname()`, `UrlKit::extractHostname()` |
| public suffix | `co.uk` | `UrlKit::extractPublicSuffix()` |
| registrable ("root") domain | `example.co.uk` | `UrlKit::domain()`, `UrlKit::extractDomain()`, `UrlKit::extractRootDomain()` |
| subdomain | `shop.eu` | `UrlKit::extractSubdomain()` |
| top-level domain | `uk` | `UrlKit::extractTLD()` |

The registrable domain is **not** guessed by splitting on dots. It comes from the
[Public Suffix List](https://publicsuffix.org/), bundled with the package.

```php
$url = 'https://Shop.EU.Example.co.uk/x';

UrlKit::extractHostname($url);     // => 'shop.eu.example.co.uk'
UrlKit::extractDomain($url);       // => 'example.co.uk'
UrlKit::extractRootDomain($url);   // => 'example.co.uk'
UrlKit::extractSubdomain($url);    // => 'shop.eu'
UrlKit::extractPublicSuffix($url); // => 'co.uk'
UrlKit::extractTLD($url);          // => 'uk'
```

These methods accept a URL or a bare host. They return `null` when there is no answer (an IP
address has no registrable domain; `co.uk` is itself a public suffix):

```php
UrlKit::extractDomain('blog.example.org'); // => 'example.org'
UrlKit::extractDomain('http://192.0.2.1/'); // => null
UrlKit::extractDomain('co.uk');             // => null
UrlKit::extractSubdomain('example.com');    // => null
```

## Private suffixes

The PRIVATE section of the list (hosting platforms such as `github.io`) is applied by default, as
browsers do for cookies. Pass `includePrivate: false` to use only ICANN rules:

```php
UrlKit::extractDomain('https://alice.github.io/');                        // => 'alice.github.io'
UrlKit::extractDomain('https://alice.github.io/', includePrivate: false); // => 'github.io'
UrlKit::compareDomain('https://a.github.io', 'https://b.github.io');      // => false
UrlKit::compareDomain('https://a.example.com', 'b.example.com');          // => true
```

`compareDomain()` and `UrlKit::isSameDomain()` compare registrable domains. `UrlKit::isSameHost()`
compares exact hosts.

## Normalization and IDN

```php
UrlKit::normalizeDomain('Example.COM.');       // => 'example.com'
UrlKit::normalizeDomain('[2001:DB8:0::1]');    // => '2001:db8::1'
UrlKit::toPunycode('bücher.de');               // => 'xn--bcher-kva.de'
UrlKit::toUnicode('xn--bcher-kva.de');         // => 'bücher.de'
UrlKit::extractHostname('https://Bücher.de/'); // => 'xn--bcher-kva.de'
```

IDN conversion uses UTS #46 (non-transitional), like modern browsers, and needs `ext-intl`.
Without it, `toPunycode()`/`toUnicode()` throw a `URLException` naming the missing extension.

## IP addresses

```php
UrlKit::extractIPAddress('http://192.0.2.1:8080/'); // => '192.0.2.1'
UrlKit::extractIPAddress('http://2130706433/');     // => '127.0.0.1'
UrlKit::extractIPAddress('http://[2001:DB8::1]/');  // => '2001:db8::1'
UrlKit::isPrivateIPAddress('http://10.1.2.3/');     // => true
UrlKit::isPrivateIPAddress('[fd00::1]');            // => true
UrlKit::isPublicIPAddress('8.8.8.8');               // => true
UrlKit::isPublicIPAddress('127.0.0.1');             // => false
UrlKit::isIPv4('http://10.0.0.1/');                 // => true
UrlKit::isIPv6('http://[::1]/');                    // => true
```

`extractIPAddress()` returns the address a browser would actually connect to, so numeric notations
(`2130706433`, `0x7f.1`, `127.1`) are decoded. Private ranges are RFC 1918, carrier-grade NAT
(`100.64.0.0/10`), IPv6 unique-local and site-local. Loopback and link-local addresses are
classified separately: they are neither private nor public.

## The Domain value object

```php
$domain = Domain::fromString('Shop.Example.COM.');

$domain->normalized();                 // => 'shop.example.com'
$domain->labels();                     // => ['shop', 'example', 'com']
$domain->isSubdomainOf('example.com'); // => true
Domain::fromString('127.1')->isNumeric(); // => true
Domain::tryFrom('not a host');         // => null
```
