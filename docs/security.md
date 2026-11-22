# Security

Himelali URLKit separates three questions:

| Question | API | Network access |
|---|---|---|
| Is this a well-formed URL? | `UrlKit::isValid()`, `UrlKit::parse()` | never |
| Is this URL acceptable under a policy? | `UrlKit::isSafeURL()`, `UrlKit::checkURL()` | never |
| Where does this host actually point? | `UrlKit::checkResolved()` | DNS, only when called |

Syntax validity is not safety: `javascript:alert(1)` is a well-formed URI.

```php
UrlKit::isValid('javascript:alert(1)');   // => true
UrlKit::isSafeURL('javascript:alert(1)'); // => false
```

## What the parser already guarantees

Every API parses input with the strict RFC 3986 parser first. It rejects:

- ASCII whitespace and control characters anywhere, including CR/LF (header injection and
  `java\tscript:` tricks);
- C1 controls, bidi formatting characters (such as U+202E), U+2028/U+2029 and U+FEFF, which are
  invisible and are not allowed in IRIs (RFC 3987);
- backslashes, so `https:\\evil.com` and `/\evil.com` never reach a browser's lenient parser;
- malformed percent-escapes, invalid ports, malformed IPv6 literals, and http(s) URLs without a host.

The parser always extracts the real host:

```php
UrlKit::host('https://trusted.com@evil.com/'); // => 'evil.com'
UrlKit::host('https://evil.com#@trusted.com'); // => 'evil.com'
UrlKit::parse("https://example.com/\u{202E}gpj.exe"); // => null
```

## Security policies

A `SecurityPolicy` is immutable. The defaults are strict:

| Rule | Default |
|---|---|
| Allowed schemes | `http`, `https` |
| Relative URLs | rejected |
| Credentials (`user:pass@`) | rejected |
| Private networks | rejected: private, loopback, link-local, unspecified, reserved and multicast IPs in any notation; `localhost`; single-label names; special-use names (`.local`, `.localdomain`, `.internal`, `.home.arpa`, `.test`, `.example`, `.invalid`, `.onion`, `.alt`, `.in-addr.arpa`, `.ip6.arpa`, `.corp`, `.home`, `.mail`, `.lan`, `.intranet`) |
| IP address hosts | allowed if public |
| Ambiguous numeric hosts (`2130706433`, `0x7f.1`, `127.1`, `0177.0.0.1`, `１２７.０.０.１`) | rejected |
| Unicode / punycode hosts | allowed |
| Ports | any |
| Encoded control characters (`%0D%0A`, `%00`, `%7F`, `%C2%85`, `%E2%80%A8`) | rejected |
| Maximum length | 8192 bytes |

"Any notation" includes:

- IPv6 that embeds IPv4 (`::ffff:127.0.0.1`, `::ffff:0:127.0.0.1`, `64:ff9b::10.0.0.1`,
  `2002:7f00:1::`), classified by the embedded address;
- IPv6 outside the global-unicast block `2000::/3`, which is never public;
- hosts written with Unicode digits or dots. Browsers and curl map `１６９.２５４.１６９.２５４`
  and `169。254。169。254` to `169.254.169.254` (UTS #46), and so does URLKit.

Without `ext-intl` that mapping is unknown, so any Unicode host fails the check (`InvalidHost`)
rather than being judged on its raw form.

```php
UrlKit::isSafeURL('https://example.com/');                // => true
UrlKit::isSafeURL('http://169.254.169.254/latest/');      // => false
UrlKit::isSafeURL('http://[::ffff:127.0.0.1]/');          // => false
UrlKit::isSafeURL('http://１６９.２５４.１６９.２５４/');  // => false

$result = UrlKit::checkURL('ftp://admin:pw@10.0.0.1/');
$result->isSafe();                     // => false
$result->violations();                 // => [Violation::SchemeNotAllowed, Violation::Credentials, Violation::PrivateNetwork]
$result->has(Violation::Credentials);  // => true
count($result->reasons());             // => 3

UrlKit::safeURL('javascript:alert(1)', '#'); // => '#'
UrlKit::assertSafeURL('vbscript:x');         // throws UnsafeURLException
```

`UnsafeURLException::violations()` returns the same list. Exception messages never contain
credentials: the whole userinfo is masked (`https://***@host`), because usernames are often tokens.
This holds even for URLs that could not be parsed.

### Presets

```php
SecurityPolicy::forOutboundRequests()->allowedPorts;  // => [80, 443]
SecurityPolicy::forLinks()->allowedSchemes;           // => ['http', 'https', 'mailto', 'tel']
SecurityPolicy::forRedirects(['*.example.com'])->allowedHosts; // => ['*.example.com']
```

- `forOutboundRequests()`: the defaults plus ports 80 and 443 only, for server-side fetching.
- `forLinks()`: http, https, mailto and tel; relative links allowed; private hosts allowed (only the
  visitor's browser reaches them).
- `forRedirects($hosts)`: relative references, or absolute URLs to the listed hosts only.

### Customizing

Every rule has an immutable wither:

```php
$policy = (new SecurityPolicy())
    ->withAllowedSchemes(['https'])
    ->withAllowedHosts(['example.com', '*.example.com'])
    ->withBlockedHosts(['admin.example.com', '203.0.113.0/24'])
    ->withAllowedPorts([443])
    ->withPrivateNetworks(false)
    ->withUnicodeHosts(false);

UrlKit::isSafeURL('https://api.example.com/', $policy);   // => true
UrlKit::isSafeURL('https://admin.example.com/', $policy); // => false
UrlKit::isSafeURL('http://api.example.com/', $policy);    // => false
```

Host patterns:

| Pattern | Matches |
|---|---|
| `example.com` | exactly that host (case, punycode and a trailing dot are normalized) |
| `*.example.com` | any subdomain, **not** `example.com` itself |
| `192.0.2.10`, `2001:db8::1` | that IP address, in any notation |
| `10.0.0.0/8`, `fc00::/7` | a CIDR block; IPv4 embedded in IPv6 is checked too |

Invalid patterns throw when the policy is created, so a typo cannot silently disable an allowlist.
`allowedHosts: null` means any host; `[]` means no host.

```php
new SecurityPolicy(allowedHosts: ['not a host']); // throws URLException
```

Set the application-wide default policy through configuration:

<!-- no-test -->
```php
UrlKit::useServices(Services::create(new Config(securityPolicy: SecurityPolicy::forOutboundRequests())));
```

## Open redirects

```php
UrlKit::isSafeRedirect('/account');                       // => true
UrlKit::isSafeRedirect('https://example.com/dashboard');  // => true
UrlKit::isSafeRedirect('//evil.com');                     // => false
UrlKit::isSafeRedirect('///evil.com');                    // => false
UrlKit::isSafeRedirect('/\evil.com');                     // => false
UrlKit::isSafeRedirect('https://example.com@evil.com/');  // => false
UrlKit::isSafeRedirect('/%0D%0ALocation:%20https://evil.com'); // => false
UrlKit::isSafeRedirect('https://accounts.example.com/', ['*.example.com']); // => true

UrlKit::safeRedirect($_GET['next'] ?? '/', '/dashboard'); // => '/'
UrlKit::safeRedirect('https://evil.com/', '/dashboard');  // => '/dashboard'
```

Absolute targets are accepted for the application host (from the configured resolver) and the
hosts you list. Without an application root and without `$allowedHosts`, only host-less references
are accepted.

## Sanitizing user-supplied links

`sanitizeURL()` prepares a URL for an `href`:

1. It trims surrounding whitespace and control characters.
2. It removes tabs and newlines anywhere, as browsers do.
3. It refuses a backslash in the authority (browsers treat `\` as `/`, so the host would be ambiguous).
4. It refuses an HTML entity before the scheme separator (`jav&#x09;ascript:`).
5. It encodes characters that must be encoded.
6. It strips credentials.
7. It checks `SecurityPolicy::forLinks()`. Anything else gives the fallback.

```php
UrlKit::sanitizeURL(' https://user:pw@example.com/my file ');  // => 'https://example.com/my%20file'
UrlKit::sanitizeURL("java\tscript:alert(1)", '#');              // => '#'
UrlKit::sanitizeURL('https://trusted.com\@evil.com/', '#');     // => '#'
UrlKit::sanitizeURL('mailto:hello@example.com');                // => 'mailto:hello@example.com'
```

The result is a URL, not HTML. Always escape it for its output context, for example with
`htmlspecialchars()`.

## SSRF: what URLKit can and cannot do

Server-side request forgery is when your server fetches a URL an attacker chose and reaches
internal services. Validation is necessary but **not sufficient**:

- a public-looking name can resolve to an internal address;
- the same name can resolve to a different address on the next lookup (DNS rebinding);
- a safe URL can redirect to an unsafe one.

URLKit does not send HTTP requests itself (except through the optional diagnostics below), so it
cannot control your HTTP client. It gives you the pieces for a correct implementation:

```php
UrlKit::checkResolved('https://hooks.example.com/')->violations(); // => [Violation::ResolvesToPrivateNetwork]

$result = UrlKit::checkResolved('https://api.example.com/webhook', SecurityPolicy::forOutboundRequests());
$result->isSafe();             // => true
$result->resolvedAddresses();  // => ['93.184.216.35']
UrlKit::services()->security->curlResolveEntries($result); // => ['api.example.com:443:93.184.216.35']
UrlKit::services()->security->connectionTarget($result)->url; // => 'https://api.example.com/webhook'
```

`checkResolved()`:

- resolves **all** A and AAAA records. It uses the union of the system resolver (which honors the
  hosts file) and DNS queries, so no path to an address is skipped;
- rejects the URL if **any** address is non-public, or matches a blocked host pattern;
- does not look up IP-literal hosts;
- returns the addresses in `resolvedAddresses()`.

Connect with exactly the URL of `connectionTarget()`. Its host is the pinned name (lowercase
punycode, no trailing dot), so the client cannot spell the host differently from the pin and
resolve it again:

<!-- no-test -->
```php
$target = UrlKit::services()->security->connectionTarget($result);

$curl = curl_init($target->url);
curl_setopt($curl, CURLOPT_RESOLVE, $target->curlResolveEntries());
curl_setopt($curl, CURLOPT_PROXY, '');            // a proxy would resolve the name itself
curl_setopt($curl, CURLOPT_NOPROXY, '*');
curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false); // validate every redirect yourself
curl_setopt($curl, CURLOPT_PROTOCOLS_STR, 'http,https');
```

For full protection you must:

1. connect only to the vetted addresses, using the target URL;
2. disable proxies, which resolve names themselves;
3. disable automatic redirects, and run every `Location` target through `checkResolved()` again;
4. restrict protocols in the HTTP client, because curl supports far more than http(s).

If your HTTP client cannot pin addresses, URLKit cannot protect you against DNS rebinding.

DNS resolution can be replaced through `Config(dnsResolver: ...)` with any
`Himelali\URLKit\Contracts\DNSResolverInterface` implementation, for example a caching resolver.

### Network diagnostics do all of this for you

URLKit's optional diagnostics (`UrlKit::isReachable()`, `httpStatus()`, `responseHeaders()`,
`redirectChain()`, `finalURL()`) are the reference implementation of the steps above. They run only
when called. They use `SecurityPolicy::forOutboundRequests()` unless you pass a policy.

Every request, including every redirect hop:

1. goes through `checkResolved()`;
2. connects only to the vetted addresses, using the pinned host name, with proxies disabled
   (including proxy environment variables);
3. checks the peer address **after connecting and before the request is sent** (PHP 8.4+ with
   libcurl 7.80+). If it is not a vetted address, nothing is sent and `UnsafeURLException` is
   thrown. On older PHP versions the same check runs after the transfer;
4. never follows redirects automatically. Each `Location` is resolved, checked from step 1 again,
   and subject to loop detection and a hop limit (`Config::$maxRedirects`, default 5).

Only headers are read; response bodies are never downloaded.

```php
UrlKit::isReachable('https://example.com/');  // => true
UrlKit::httpStatus('https://example.com/missing'); // => 404
UrlKit::redirectChain('http://example.com/'); // => [['url' => 'http://example.com/', 'status' => 301], ['url' => 'https://example.com/', 'status' => 200]]
UrlKit::finalURL('https://example.com/go');   // throws UnsafeURLException
UrlKit::isReachable('https://example.com/go'); // => false
```

The default transport is `CurlTransport` (needs `ext-curl`). `GuzzleTransport` is available when
`guzzlehttp/guzzle` (7 or 8) is installed:

<!-- no-test -->
```php
use Himelali\URLKit\Integrations\Guzzle\GuzzleTransport;

UrlKit::useServices(Services::create(new Config(httpTransport: new GuzzleTransport())));
```

`GuzzleTransport` pins through Guzzle's cURL handler. If you pass your own client and its handler
cannot report the peer address (any non-cURL handler), every request fails with
`UnsafeURLException` rather than running unpinned.

## Signed and temporary URLs

Signed URLs prove that a link was generated by your application and has not been changed. Set a
key of at least 32 bytes, kept out of version control:

<!-- no-test -->
```php
SignatureManager::generateKey(); // once, then store it in your secret store

UrlKit::useServices(Services::create(new Config(signingKey: getenv('URL_SIGNING_KEY'))));
```

```php
$link = UrlKit::generateSignedURL('https://example.com/unsubscribe', ['user' => 42]);
$download = UrlKit::temporary('https://example.com/download/report.pdf', 3600); // expires in 1 hour

UrlKit::verifySignature($link);                                 // => true
UrlKit::verifySignature($download);                             // => true
UrlKit::verifySignature(str_replace('user=42', 'user=43', $link)); // => false
UrlKit::verifySignature($link . '&admin=1');                    // => false
UrlKit::isExpired($download);                                   // => false
UrlKit::expireAt($link);                                        // => null
strlen(SignatureManager::generateKey()) >= 32;               // => true
```

What is signed:

- the URL after `normalize()`, so `EXAMPLE.com` and `example.com` are the same resource;
- without the fragment, which browsers never send;
- with query parameters sorted by name, so parameter order does not matter.

Any change to the scheme, host, port, path or a parameter value invalidates the signature. That
includes adding or removing a parameter and changing the expiry.

Verification:

- uses HMAC-SHA256 and `hash_equals()` (constant time);
- rejects a repeated `signature` or `expires` parameter, including bracket forms such as
  `signature[x]`, so parameter pollution cannot confuse the check;
- rejects any path with dot segments (`/x/../a`, also `%2E%2E`). Signing removes them, and a router
  that reads the raw request path would otherwise see a different path from the one signed;
- rejects expired URLs. The expiry is signed and cannot be extended.

```php
UrlKit::verifySignature(str_replace('/unsubscribe', '/x/../unsubscribe', $link)); // => false
```

To rotate keys, sign with the new key and keep accepting the old one for a while:
`new Config(signingKey: $new, previousSigningKeys: [$old])`.

`UrlKit::isExpired()` and `UrlKit::expireAt()` only read the expiry; they do not check the signature.
Always authorize with `verifySignature()`.

## Other helpers

```php
UrlKit::isAllowedScheme('https://example.com');                     // => true
UrlKit::isAllowedHost('https://api.example.com', ['*.example.com']); // => true
UrlKit::isBlockedHost('http://10.1.2.3', ['10.0.0.0/8']);           // => true
UrlKit::isPrivateHost('printer.local');                             // => true
UrlKit::isPublicHost('example.com');                                // => true
UrlKit::validateIPAddress('8.8.8.8');                               // => true
UrlKit::validateIPAddress('10.0.0.1', allowPrivate: true);          // => true
UrlKit::validateIPAddress('0x08080808');                            // => false
UrlKit::make('https://example.com/')->isSafe();                     // => true
UrlKit::make('http://10.0.0.1/')->checkSecurity()->isSafe();        // => false
```

## Limitations

- `isPrivateHost()` and `isPublicHost()` are syntactic. Only `checkResolved()` knows where a name
  points.
- IDN homographs (`аpple.com` with a Cyrillic `а`) are valid hostnames. Reject them with
  `withUnicodeHosts(false)` when that matters.
- The non-public suffix list covers reserved and never-delegated names. Internal zones under real
  public domains (for example `internal.example.com`) can only be caught by `checkResolved()`.
- `UrlKit::deepLink()` refuses a denylist of dangerous schemes (`javascript`, `data`, `file`,
  `ms-msdt`, `search-ms`, …). A denylist can never be complete: when the scheme comes from user
  input, check it against your own allowlist.
- `contains()`, `startsWith()` and `endsWith()` are plain string tests, not security checks:

```php
UrlKit::startsWith('https://example.com.evil.com/', 'https://example.com'); // => true
```

## Reporting a vulnerability

Please report security issues privately, as described in [CONTRIBUTING.md](../CONTRIBUTING.md#security),
not in public issues.
