# Validation

Validation answers "is this well-formed?". It is **not** a security check: see
[security](security.md) for "is this safe to follow, fetch or redirect to?".

```php
UrlKit::isValid('javascript:alert(1)');   // => true
UrlKit::isSafeURL('javascript:alert(1)'); // => false
```

All predicates on this page return `false` for input that cannot be parsed; none of them throws.

## Accepted and rejected input

The parser follows RFC 3986 strictly.

Accepted:

- absolute URLs, relative references (`/path`, `path`, `?q`, `#f`) and protocol-relative URLs
  (`//host/path`);
- IPv4 and bracketed IPv6 hosts, credentials, ports 0–65535;
- Unicode (IRI) characters in hosts, paths, queries and fragments;
- unencoded `[` and `]` in queries and fragments (PHP-style `tags[]=a`).

Rejected (`InvalidURLException`, or `false`/`null` from predicates):

- ASCII whitespace and control characters anywhere, including CR/LF;
- C1 controls, bidi formatting characters, U+2028/U+2029 and U+FEFF;
- malformed percent-escapes (`%zz`, a trailing `%`);
- characters that must be encoded (`<`, `>`, `\`, `^`, `` ` ``, `{`, `|`, `}`, `"`);
- invalid schemes, non-numeric or out-of-range ports, malformed IPv6, IPvFuture and zone ids;
- http, https, ws, wss and ftp URLs without a host.

Nothing is guessed: `example.com/path` has no scheme, so it is a relative path.

```php
UrlKit::isValidReference('/products?page=2');  // => true
UrlKit::isValidReference('https://exa mple.com'); // => false
UrlKit::isValidReference('https://example.com/%zz'); // => false
UrlKit::isValidReference('http:///path');      // => false
```

The port is stored as an integer, so it is the one component that does not round-trip
character-for-character:

```php
UrlKit::parse('https://example.com:0443/a')->toString(); // => 'https://example.com:443/a'
UrlKit::parse('https://example.com:/a')->toString();     // => 'https://example.com/a'
UrlKit::parse('https://example.com/a?#')->toString();    // => 'https://example.com/a?#'
```

## isValid() vs isValidReference()

`isValid()` means a valid **absolute** URL. For http, https, ws, wss and ftp the host must also be a
real hostname or IP address, which is stricter than the RFC "reg-name" syntax.

```php
UrlKit::isValid('https://example.com/a');          // => true
UrlKit::isValid('mailto:a@example.com');           // => true
UrlKit::isValid('/relative');                      // => false
UrlKit::isValid('https://exa!mple.com/');          // => false
UrlKit::isValid('HTTPS://example.com', ['https']); // => true
UrlKit::isValid('ftp://example.com', ['https']);   // => false
```

## Predicates

```php
$url = 'https://u:p@example.com:8080/file.PDF?a=1#top';

UrlKit::isAbsolute($url);            // => true
UrlKit::isRelative('//example.com'); // => true
UrlKit::isSecure('wss://example.com'); // => true
UrlKit::isHTTP($url);                // => false
UrlKit::isHTTPS($url);               // => true
UrlKit::hasQuery($url);              // => true
UrlKit::hasQuery($url, 'a');         // => true
UrlKit::hasFragment($url);           // => true
UrlKit::hasPort($url);               // => true
UrlKit::hasPort('https://example.com:443'); // => true
UrlKit::hasCredentials($url);        // => true
UrlKit::hasExtension($url, 'pdf');   // => true
```

`isSecure()` means https, wss or ftps. `isHTTP()` means exactly `http`.

## Hosts and origins

```php
UrlKit::isExternal('https://evil.com/');            // => true
UrlKit::isExternal('/about');                       // => false
UrlKit::isExternal('///evil.com');                  // => true
UrlKit::isInternal('https://example.com/cart');     // => true
UrlKit::isSameHost('https://Example.com', 'http://example.com.'); // => true
UrlKit::isSameDomain('https://a.example.co.uk', 'https://b.example.co.uk'); // => true
UrlKit::isSameOrigin('https://example.com/a', 'https://example.com:443/b'); // => true
UrlKit::isSameOrigin('https://example.com', 'http://example.com');          // => false
UrlKit::isLocal('http://localhost:3000');           // => true
UrlKit::isLocal('http://0.0.0.0/');                 // => true
UrlKit::isLoopback('http://[::ffff:127.0.0.1]/');   // => true
```

`isExternal()` and `isInternal()` compare against the application root unless you pass a base.
Subdomains are external; use `isSameDomain()` for registrable-domain semantics. `///evil.com` is
external because browsers open it as `evil.com`.

## Bulk validation

```php
UrlKit::validateAll(['home' => 'https://example.com', 'bad' => 'not a url']); // => ['home' => true, 'bad' => false]
```
