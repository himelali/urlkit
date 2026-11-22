# Encoding

URL components have different rules for which characters must be percent-encoded. URLKit's
component encoders know those rules, so:

- they encode only what must be encoded in that component;
- they **never double-encode** an existing, valid escape;
- running them twice gives the same result.

```php
UrlKit::encodePath('/my files/report.pdf'); // => '/my%20files/report.pdf'
UrlKit::encodePath('/my%20files/report.pdf'); // => '/my%20files/report.pdf'
UrlKit::encodePath('/100%');                // => '/100%25'
UrlKit::encodePath('/a?b#c');               // => '/a%3Fb%23c'
UrlKit::encodePath('/ঢাকা');                // => '/%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE'
```

## Component encoders

| Method | Keeps | Use for |
|---|---|---|
| `UrlKit::encodePath()` | `/`, `:`, `@`, sub-delims, valid escapes | whole paths |
| `UrlKit::encodeSegment()` | as path, but encodes `/` | one segment |
| `UrlKit::encodeQuery()` | `&`, `=`, `/`, `?`, `[`, `]` and the above | whole query strings |
| `UrlKit::encodeFragment()` | like a query | fragments |

```php
UrlKit::encodeSegment('a/b c');                 // => 'a%2Fb%20c'
UrlKit::encodeQuery('q=a b&tags[]=x');          // => 'q=a%20b&tags[]=x'
UrlKit::encodeFragment('section 1/?x');         // => 'section%201/?x'
```

## Decoders

```php
UrlKit::decodePath('/my%20file/a%2Fb'); // => '/my file/a%2Fb'
UrlKit::decodeSegment('a%2Fb%20c');     // => 'a/b c'
UrlKit::decodeQuery('q=a+b%20c');       // => 'q=a b c'
UrlKit::decodeFragment('section%201');  // => 'section 1'
```

`decodePath()` keeps `%2F` encoded: decoding it would change the path's structure. `decodeQuery()`
treats `+` as a space, like `$_GET`.

## Form and RFC 3986 encoding

For single values, choose explicitly:

```php
UrlKit::encode('a b&c');     // => 'a+b%26c'
UrlKit::decode('a+b%26c');   // => 'a b&c'
UrlKit::rawEncode('a b+c');  // => 'a%20b%2Bc'
UrlKit::rawDecode('a%20b+c'); // => 'a b+c'
```

`encode()`/`decode()` are `application/x-www-form-urlencoded` (`urlencode()`), and
`rawEncode()`/`rawDecode()` are RFC 3986 (`rawurlencode()`).

## Where encoding happens automatically

Setters that take plain text encode for you; parsing never does:

```php
UrlKit::withPath('https://example.com/', '/my docs');        // => 'https://example.com/my%20docs'
UrlKit::addQuery('https://example.com/', 'q', 'a&b=c');      // => 'https://example.com/?q=a%26b%3Dc'
UrlKit::parse('https://example.com/my docs');                // => null
```

Malformed input is rejected rather than repaired. Encode user input first, or use a setter.
