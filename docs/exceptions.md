# Exceptions

```text
RuntimeException
└── Himelali\URLKit\Exceptions\URLException            base of every URLKit exception
    ├── InvalidURLException                            malformed URL or component
    │   └── InvalidSchemeException                     malformed or forbidden scheme
    └── UnsafeURLException                             rejected by a security policy
```

Catch `URLException` to handle every URLKit failure in one place.

```php
UrlKit::parseOrFail('https://exa mple.com');           // throws InvalidURLException
UrlKit::parseOrFail('ht_tp://example.com');             // throws InvalidSchemeException
UrlKit::assertSafeURL('http://127.0.0.1/');             // throws UnsafeURLException
UrlKit::fill('/users/{id}', []);                        // throws URLException
UrlKit::deepLink('javascript', 'alert(1)');             // throws InvalidSchemeException
```

## When methods throw

- **Predicates (`is*()`, `has*()`) never throw.** Unparseable input returns `false`.
- **Lookups with a nullable result return `null`** instead of throwing: `UrlKit::parse()`,
  `UrlKitBuilder::parse()`, `Domain::tryFrom()`, `UrlKit::safeURL()`.
- **Everything else throws `InvalidURLException`** for input that cannot be parsed.

```php
UrlKit::isValid('https://exa mple.com');  // => false
UrlKit::parse('https://exa mple.com');    // => null
UrlKit::safeURL('javascript:x', '#');     // => '#'
UrlKit::host('https://exa mple.com');     // throws InvalidURLException
```

## Security violations

`UnsafeURLException::violations()` lists every reason as a `Violation` enum case:

```php
try {
    UrlKit::assertSafeURL('ftp://user:pw@10.0.0.1/');
} catch (UnsafeURLException $e) {
    $e->violations(); // => [Violation::SchemeNotAllowed, Violation::Credentials, Violation::PrivateNetwork]
}
```

## Messages are safe to log

Exception messages:

- mask the whole userinfo (`https://***@host`), because usernames are often tokens;
- escape control characters (C0, C1, DEL, U+2028/U+2029);
- truncate URLs to 200 bytes.

```php
try {
    UrlKit::parseOrFail("https://token123@example.com/\r\nX-Injected: 1");
} catch (InvalidURLException $e) {
    str_contains($e->getMessage(), 'token123'); // => false
    str_contains($e->getMessage(), "\r\n");     // => false
}
```

Missing optional extensions produce a clear message instead of a wrong result, for example
`The PHP "intl" extension is required for internationalized domain names.`
