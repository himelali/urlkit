# Static API reference

`Himelali\URLKit\UrlKit` is a static facade over URLKit's services.

- Methods that change a URL return the **new URL as a string**; the input is never modified.
- Component getters return components **as written** (still percent-encoded). `segments()`,
  `filename()`, `getQuery()` and similar return decoded values.
- `is*()`/`has*()` predicates **never throw**; unparseable input returns `false`.
- Other methods throw `InvalidURLException` for unparseable input.
- Every URL argument accepts a string, a `Stringable`, a `URLComponents` or a `UrlKitBuilder`.

Examples run in the [documented environment](quick-start.md#the-example-environment)
(root `https://example.com`, current request `https://example.com/products?page=2`).

## Version

| Method | Description |
|---|---|
| `UrlKit::VERSION` | The library version constant (Semantic Versioning, e.g. `1.0.0`) |
| `UrlKit::version()` | The same, as a method |
| `UrlKit::versionCompare($version, $operator = '>=')` | The installed version compared with `$version`, like `version_compare(PHP_VERSION, ...)`. Operators: `<`, `<=`, `>`, `>=`, `==`, `!=`. Missing parts count as zero, so `'1.2'` means `1.2.0` |

```php
UrlKit::version() === UrlKit::VERSION;       // => true
UrlKit::versionCompare('1.0');               // => true
UrlKit::versionCompare('2.0', '<');          // => true
UrlKit::versionCompare('1.0.0-beta.1', '>'); // => true
UrlKit::versionCompare('^1.0');              // throws URLException
```

Use it to guard code that needs a newer URLKit feature. For dependency resolution, use Composer
constraints (`"himelali/urlkit": "^1.2"`) instead.

## Configuration

| Method | Description |
|---|---|
| `UrlKit::services()` | The shared `Services` (created with defaults on first use) |
| `UrlKit::useServices($services)` | Replace the shared services; `null` restores the defaults |
| `UrlKit::setResolver($resolver)` | Use another `URLResolverInterface`, keeping the other services |
| `UrlKit::resolver()` | The current resolver |
| `UrlKit::make($url)` | An immutable [`UrlKitBuilder`](fluent-api.md) using the same services |

## A. URL information

| Method | Returns |
|---|---|
| `UrlKit::current()` | Current request URL without the query (`null` without a request) |
| `UrlKit::full()` | Current request URL with the query |
| `UrlKit::previous($default = null)` | Referer when it is a valid http(s) URL, else `$default` |
| `UrlKit::root()` | Application root without trailing slash |
| `UrlKit::home()` | Application root with trailing slash |
| `UrlKit::base($url = current)` | Scheme and authority as written, without path, query and fragment |
| `UrlKit::origin($url = current)` | Normalized origin (`scheme://host[:port]`) |
| `UrlKit::scheme($url)`, `UrlKit::host($url)`, `UrlKit::path($url)`, `UrlKit::query($url)`, `UrlKit::fragment($url)` | The component as written |
| `UrlKit::hostname($url)` | Normalized host: lowercase, punycode, no trailing dot; IPv6 without brackets |
| `UrlKit::domain($url)` | Registrable domain (Public Suffix List) |
| `UrlKit::port($url, $effective = false)` | Explicit port, or with `$effective` the scheme default |
| `UrlKit::username($url)`, `UrlKit::password($url)`, `UrlKit::authority($url)` | Credentials and authority as written |
| `UrlKit::segments($url)`, `UrlKit::segment($url, $index, $default)` | Decoded path segments; 1-based index, negative from the end |
| `UrlKit::firstSegment($url)`, `UrlKit::lastSegment($url)` | First and last decoded segment |
| `UrlKit::filename($url)`, `UrlKit::extension($url)`, `UrlKit::directory($url)` | File name, extension and directory of the path |
| `UrlKit::parse($url)`, `UrlKit::parseOrFail($url)` | `URLComponents`; `null` or exception when invalid |
| `UrlKit::inspect($url)` | Detailed breakdown (passwords masked) |
| `UrlKit::metadata($url)` | Boolean facts and counts |

```php
UrlKit::base('https://user@Example.com:8080/a?b#c'); // => 'https://user@Example.com:8080'
UrlKit::origin('HTTPS://Example.com:443/a');          // => 'https://example.com'
UrlKit::hostname('https://Bücher.DE./a');              // => 'xn--bcher-kva.de'
UrlKit::port('https://example.com', effective: true); // => 443
UrlKit::segment('https://example.com/a/b/c', -1);      // => 'c'
UrlKit::directory('https://example.com/a/b/c.txt');   // => '/a/b'
UrlKit::home();                                       // => 'https://example.com/'
UrlKit::inspect('https://u:secret@example.com/')['password']; // => '********'
UrlKit::metadata('https://example.com/a/b?x=1')['depth'];     // => 2
```

## B. Creation and manipulation

| Method | Description |
|---|---|
| `UrlKit::to($path, $query = [], $secure = null)` | URL under the application root (keeps its base path) |
| `UrlKit::build($parts)` | URL from plain parts (`scheme`, `user`/`username`, `pass`/`password`, `host`, `port`, `path`, `query`, `fragment`) |
| `UrlKit::join($base, ...$paths)`, `UrlKit::concat($base, ...$paths)` | Append path parts with exactly one `/` |
| `UrlKit::append($url, ...$paths)`, `UrlKit::prepend($url, $path)` | Aliases of `appendPath()` / `prependPath()` |
| `UrlKit::withScheme()`, `UrlKit::withHost()`, `UrlKit::withPort()`, `UrlKit::withPath()`, `UrlKit::withQuery()`, `UrlKit::withFragment()` | Replace a component (plain text is encoded as needed) |
| `UrlKit::withoutQuery()`, `UrlKit::withoutFragment()`, `UrlKit::withoutCredentials()` | Remove a component |
| `UrlKit::resolve($base, $reference)` | RFC 3986 reference resolution, exactly like a browser |
| `UrlKit::absolute($reference, $base = root)` | Resolve against a base (default: the application root) |
| `UrlKit::relative($url, $base = current)` | Shortest reference that resolves back to `$url` exactly |

```php
UrlKit::to('/a/b', secure: false);                          // => 'http://example.com/a/b'
UrlKit::concat('https://example.com/', '/api/', 'v1');      // => 'https://example.com/api/v1'
UrlKit::withQuery('https://example.com/a', ['page' => 2]);  // => 'https://example.com/a?page=2'
UrlKit::withFragment('https://example.com/a', 'part 2');    // => 'https://example.com/a#part%202'
UrlKit::resolve('https://example.com/docs/intro', '../api'); // => 'https://example.com/api'
UrlKit::absolute('/pricing');                               // => 'https://example.com/pricing'
UrlKit::relative('https://example.com/products/42');        // => 'products/42'
```

`to('/x')` appends under the root, including its base path. `absolute('/x')` resolves like a
browser, so `/x` goes to the host root.

## C. Validation

Syntax only; see [security](security.md) for safety checks.

| Method | True when |
|---|---|
| `UrlKit::isValid($url, $schemes = null)` | Valid absolute URL (web schemes need a real host); optional scheme allowlist |
| `UrlKit::isValidReference($url)` | Any valid absolute or relative reference |
| `UrlKit::isAbsolute($url)`, `UrlKit::isRelative($url)` | Has / has no scheme |
| `UrlKit::isSecure($url)` | Scheme is https, wss or ftps |
| `UrlKit::isHTTP($url)`, `UrlKit::isHTTPS($url)` | Scheme is exactly http / https |
| `UrlKit::isExternal($url, $base = root)`, `UrlKit::isInternal($url, $base = root)` | Another host than the base (subdomains are external) |
| `UrlKit::isSameHost($a, $b)` | Same normalized host |
| `UrlKit::isSameDomain($a, $b)` | Same registrable domain |
| `UrlKit::isSameOrigin($a, $b)` | Same scheme, host and effective port |
| `UrlKit::hasQuery($url, $key = null)`, `UrlKit::hasFragment()`, `UrlKit::hasPort()`, `UrlKit::hasCredentials()` | The component is present |
| `UrlKit::hasExtension($url, $extensions = null)` | The path has a file extension (optionally one of the list) |
| `UrlKit::isLocal($urlOrHost)` | localhost names, loopback or unspecified addresses |
| `UrlKit::isLoopback($urlOrHost)` | Loopback address in any notation, or a localhost name |
| `UrlKit::isIPv4($urlOrHost)`, `UrlKit::isIPv6($urlOrHost)` | The host is an IP literal |

```php
UrlKit::isValid('mailto:a@example.com');                  // => true
UrlKit::isValid('ftp://example.com', ['http', 'https']);  // => false
UrlKit::isExternal('https://blog.example.com/');          // => true
UrlKit::isSameDomain('https://a.example.com', 'https://b.example.com'); // => true
UrlKit::hasExtension('https://example.com/a.PDF', ['pdf', 'doc']);    // => true
UrlKit::isLoopback('http://2130706433/');                 // => true
```

## D. Query management

| Method | Description |
|---|---|
| `UrlKit::getQuery($url, $key, $default = null)` | One value; `"a[b]"` reads nested values |
| `UrlKit::getQueries($url)` | All parameters as a nested array, like `$_GET` |
| `UrlKit::addQuery($url, $key, $value)` | Append (repeated keys allowed) |
| `UrlKit::setQuery($url, $key, $value)` | Replace every occurrence, at the first position |
| `UrlKit::updateQuery($url, $key, $value)` | Set only parameters that already exist |
| `UrlKit::mergeQuery($url, $parameters)` | Deep merge (nested arrays merged recursively) |
| `UrlKit::replaceQuery($url, $parameters)` | Replace the whole query |
| `UrlKit::removeQuery($url, $keys)`, `UrlKit::clearQuery($url)` | Remove parameters / the whole query |
| `UrlKit::hasQueryKey($url, $key)` | The parameter exists |
| `UrlKit::queryCount($url)`, `UrlKit::queryKeys($url)`, `UrlKit::queryValues($url)`, `UrlKit::queryString($url)` | Inspect the query |
| `UrlKit::onlyQuery($url, $keys)`, `UrlKit::exceptQuery($url, $keys)`, `UrlKit::filterQuery($url, $callback)` | Keep or drop parameters |
| `UrlKit::sortQuery($url, $comparator = null)` | Stable sort by name |
| `UrlKit::renameQuery($url, $from, $to)`, `UrlKit::toggleQuery($url, $key, $value)` | Rename; remove if present, else set |

See [query management](query-management.md).

## E. Path management

| Method | Description |
|---|---|
| `UrlKit::appendPath($url, ...$paths)`, `UrlKit::addPath()` | Append with exactly one `/` |
| `UrlKit::prependPath($url, $path)` | Prepend |
| `UrlKit::removePath($url, $segment)` | Remove a segment (or sequence) everywhere, or the one at a position |
| `UrlKit::replacePath($url, $search, $replace)` | Replace whole segments |
| `UrlKit::normalizePath($url)` | Normalize escapes, then remove dot segments (absolute paths) |
| `UrlKit::cleanPath($url)` | `normalizePath()` plus collapsed slashes and no trailing slash |
| `UrlKit::trimPath($url)` | Remove leading and trailing slashes (a host keeps the leading one) |
| `UrlKit::pathSegments($url)`, `UrlKit::pathDepth($url)` | Segments and their number |
| `UrlKit::pathContains()`, `UrlKit::pathStartsWith()`, `UrlKit::pathEndsWith()` | String tests on the decoded path |
| `UrlKit::addLeadingSlash()`, `UrlKit::removeLeadingSlash()`, `UrlKit::addTrailingSlash()`, `UrlKit::removeTrailingSlash()` | Slash control |
| `UrlKit::removeDotSegments($url)` | RFC 3986 dot-segment removal |

See [path management](path-management.md).

## F. Encoding

These operate on component strings, not whole URLs. See [encoding](encoding.md).

| Method | Description |
|---|---|
| `UrlKit::encode()`, `UrlKit::decode()` | Form encoding (space is `+`) |
| `UrlKit::rawEncode()`, `UrlKit::rawDecode()` | RFC 3986 encoding (space is `%20`) |
| `UrlKit::encodePath()`, `UrlKit::decodePath()` | Path (keeps `/`; `%2F` stays encoded when decoding) |
| `UrlKit::encodeSegment()`, `UrlKit::decodeSegment()` | One path segment (`/` is encoded) |
| `UrlKit::encodeQuery()`, `UrlKit::decodeQuery()` | Query string (keeps `&` and `=`) |
| `UrlKit::encodeFragment()`, `UrlKit::decodeFragment()` | Fragment |

## G. Domain management

URL or bare host accepted. See [domain management](domain-management.md).

| Method | Returns |
|---|---|
| `UrlKit::extractDomain()`, `UrlKit::extractRootDomain()` | Registrable domain (`example.co.uk`) |
| `UrlKit::extractHostname()` | Normalized hostname |
| `UrlKit::extractSubdomain()` | Labels left of the registrable domain |
| `UrlKit::extractPublicSuffix()` | Public suffix (`co.uk`) |
| `UrlKit::extractTLD()` | Last label (`uk`) |
| `UrlKit::extractIPAddress()` | The IP a browser would connect to, canonical |
| `UrlKit::normalizeDomain($host)` | Normalized bare host |
| `UrlKit::compareDomain($a, $b)` | Same registrable domain |
| `UrlKit::isPrivateIPAddress()`, `UrlKit::isPublicIPAddress()` | IP classification |
| `UrlKit::toPunycode($host)`, `UrlKit::toUnicode($host)` | IDN conversion (needs `ext-intl`) |

## H. Normalization

See [normalization](normalization.md).

| Method | Description |
|---|---|
| `UrlKit::normalize($url)` | RFC 3986 section 6 safe normalization |
| `UrlKit::canonicalize($url, $sortQuery = false)`, `UrlKit::canonical()` | `normalize()` plus punycode host, collapsed slashes, no tracking parameters, empty `?` or fragment |
| `UrlKit::isNormalized()`, `UrlKit::isCanonical()` | The URL is already in that form |
| `UrlKit::lowercaseHost()`, `UrlKit::normalizeScheme()`, `UrlKit::removeDefaultPort()`, `UrlKit::normalizeEncoding()` | Individual steps |
| `UrlKit::removeDuplicateSlashes()`, `UrlKit::removeWWW()`, `UrlKit::addWWW()` | Opinionated host and path steps |
| `UrlKit::removeEmptyQuery()`, `UrlKit::removeEmptyParameters()` | Drop an empty `?` / empty parameters |
| `UrlKit::removeTrackingParameters($url, $parameters = null)` | Drop `utm_*`, `gclid`, `fbclid`, … |
| `UrlKit::sortParameters($url)` | Stable sort of query parameters |

## I. Comparison

| Method | Description |
|---|---|
| `UrlKit::equals($a, $b)` | Exact equality of the URLs as written |
| `UrlKit::equivalent($a, $b, $ignoreQueryOrder = false, $ignoreFragment = false)` | Equality after `normalize()` |
| `UrlKit::contains()`, `UrlKit::startsWith()`, `UrlKit::endsWith()` | Plain string tests (not security checks) |
| `UrlKit::matches($url, $patterns)` | Wildcards: `*` stays within a segment, `**` matches anything |
| `UrlKit::comparePath($a, $b)` | Equal paths after normalization |
| `UrlKit::compareOrigin($a, $b)` | Same origin |
| `UrlKit::compareQuery($a, $b, $ignoreOrder = false)` | Equal decoded parameters |
| `UrlKit::diff($from, $to)` | Component differences (passwords masked) |

```php
UrlKit::equals('https://EXAMPLE.com/a', 'https://example.com/a');     // => false
UrlKit::equivalent('https://EXAMPLE.com:443/a', 'https://example.com/a'); // => true
UrlKit::matches('https://api.example.com/v1/users', 'https://*.example.com/**'); // => true
UrlKit::matches('https://api.example.com.evil.com/', 'https://*.example.com/**'); // => false
UrlKit::compareQuery('/?a=1&b=2', '/?b=2&a=1', ignoreOrder: true);    // => true
UrlKit::diff('https://a.com/x', 'https://b.com/x');                   // => ['host' => ['from' => 'a.com', 'to' => 'b.com']]
```

## J. Slugs

See [helpers](helpers.md#slugs): `UrlKit::slug()`, `UrlKit::slugify()`, `UrlKit::sanitize()`, `UrlKit::unslug()`,
`UrlKit::isSlug()`, `UrlKit::transliterate()`, `UrlKit::slugToTitle()`.

## K. Security

See [security](security.md).

| Method | Description |
|---|---|
| `UrlKit::checkURL($url, $policy = null)` | `SecurityResult` with every violation (no network) |
| `UrlKit::isSafeURL()`, `UrlKit::safeURL($url, $fallback)`, `UrlKit::assertSafeURL()` | Policy check as bool, value or exception |
| `UrlKit::checkResolved($url, $policy = null)` | Policy check plus DNS (the only check that resolves names) |
| `UrlKit::isAllowedScheme()`, `UrlKit::isAllowedHost()`, `UrlKit::isBlockedHost()` | Scheme and host-pattern tests |
| `UrlKit::sanitizeURL($url, $fallback = null)` | Make a user-supplied link safe for an `href` |
| `UrlKit::isPrivateHost()`, `UrlKit::isPublicHost()` | Syntactic host classification |
| `UrlKit::validateIPAddress($ip, $allowPrivate = false)` | Standard-notation, globally routable IP |
| `UrlKit::isSafeRedirect($target, $allowedHosts = [], $base = root)`, `UrlKit::safeRedirect($target, $fallback = '/')` | Open-redirect protection |

## L. SEO and tracking

See [helpers](helpers.md#seo-and-tracking): `UrlKit::canonicalUrl()`, `UrlKit::openGraphUrl()`,
`UrlKit::alternateUrl()`, `UrlKit::hreflang()`, `UrlKit::addUTM()`, `UrlKit::getUTM()`, `UrlKit::removeUTM()`,
`UrlKit::stripTracking()`, `UrlKit::addTracking()`, `UrlKit::getTracking()`.

## M. Templates

See [templates](templates.md): `UrlKit::template()`, `UrlKit::compile()`, `UrlKit::expand()`, `UrlKit::fill()`,
`UrlKit::interpolate()`, `UrlKit::extractPlaceholders()`, `UrlKit::hasPlaceholder()`.

## N. Assets

See [helpers](helpers.md#assets): `UrlKit::asset()`, `UrlKit::secureAsset()`, `UrlKit::image()`,
`UrlKit::file()`, `UrlKit::media()`, `UrlKit::storage()`, `UrlKit::public()`, `UrlKit::cdn()`, `UrlKit::versioned()`,
`UrlKit::withCacheBuster()`.

## O. Protocol helpers

See [helpers](helpers.md#protocol-links): `UrlKit::mailto()`, `UrlKit::tel()`, `UrlKit::sms()`,
`UrlKit::whatsapp()`, `UrlKit::telegram()`, `UrlKit::ftp()`, `UrlKit::websocket()`, `UrlKit::secureWebsocket()`,
`UrlKit::deepLink()`.

## P. Signed and temporary URLs

See [security](security.md#signed-and-temporary-urls): `UrlKit::generateSignedURL()`,
`UrlKit::verifySignature()`, `UrlKit::temporary()`, `UrlKit::isExpired()`, `UrlKit::expireAt()`,
`UrlKit::generateToken()`.

## Q. Collections and extraction

See [collections](collections.md): `UrlKit::collect()`, `UrlKit::extract()`, `UrlKit::extractAll()`,
`UrlKit::extractFirst()`, `UrlKit::extractEmails()`, `UrlKit::extractDomains()`, `UrlKit::replaceURLs()`,
`UrlKit::removeURLs()`, `UrlKit::validateAll()`, `UrlKit::normalizeAll()`.

## R. Network diagnostics

Explicit only, SSRF-checked on every hop; see [security](security.md#network-diagnostics-do-all-of-this-for-you):
`UrlKit::isReachable()`, `UrlKit::httpStatus()`, `UrlKit::responseHeaders()`, `UrlKit::redirectChain()`,
`UrlKit::finalURL()`.
