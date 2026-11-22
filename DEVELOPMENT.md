# Himelali URLKit: Development Checklist

Living document. It records the audit, the design decisions and the status of every milestone.
Status keys: ✅ done and tested · 🟡 partial · ⬜ not started.

---

## Phase 1: Repository audit (2026-11-22)

### A. Repository audit

| Item | Finding |
|---|---|
| `composer.json` | Present and valid. Package identity, author, autoload and scripts match the brief. |
| `README.md`, `LICENSE`, `CHANGELOG.md`, `.gitignore` | Existed as **0-byte placeholders** |
| `src/`, `tests/`, `docs/` | **Empty directories** |
| Git | **Not a git repository.** The `dev-main => 1.x-dev` branch alias assumes a `main` branch |
| Tooling configs | None (`phpunit.xml`, `phpstan.neon`, `.php-cs-fixer.php` missing) |
| Local toolchain | PHP 8.5.4 with intl, mbstring, openssl, sodium, curl; Composer 2.9.5 |

### B. Existing implementation report

No PHP code existed. The only work to preserve was the package identity in `composer.json`, which is unchanged.
The author later added `email` and `role`, and that edit is kept.

### C. Feature matrix (brief sections 6 to 7)

| Module | Status | Notes |
|---|---|---|
| Parsing and URL semantics (§9) | ✅ | `Parser`, `URLComponents` |
| Value objects (§8) | ✅ | Plus `URLTemplate` (RFC 6570). Registrable-domain extraction lives in `DomainManager` (PSL), not in `Domain` |
| Encoding (F) | ✅ | `Encoder` service plus all 12 facade methods |
| A. URL information | ✅ | All methods, including `make()`. `inspect()` masks passwords |
| B. Creation and manipulation | ✅ | `to`, `build`, `join`/`concat`, `append`/`prepend`, `with*`, `without*`, `resolve`, `absolute`, `relative` |
| C. Validation | ✅ | All 19 facade methods, plus `isValidReference` and `isSameHost`. Predicates never throw |
| D. Query management | ✅ | All 20 facade methods |
| E. Path management | ✅ | All 16 facade methods, plus `pathStartsWith`/`pathEndsWith` |
| G. Domain management | ✅ | All 12 facade methods, plus `extractPublicSuffix` |
| H. Normalization | ✅ | All 15 facade methods, plus `isNormalized` and `removeEmptyParameters` |
| I. Comparison | ✅ | `ComparisonManager` plus all 10 facade methods. Exact `equals()` vs normalized `equivalent()`; segment-aware `matches()` |
| J. Slugs | ✅ | `SlugManager`: ASCII slugs via intl `Any-Latin; Latin-ASCII` or a built-in Latin map (no locale-dependent iconv); Unicode-preserving `sanitize()` |
| K. Security | ✅ | `SecurityManager`, `SecurityPolicy` (default-deny, presets), `SecurityResult`/`Violation`; all facade methods plus `checkURL`, `assertSafeURL`, `checkResolved`, `isSafeRedirect`, `safeRedirect`. Documented in `docs/security.md` |
| L. SEO and tracking | ✅ | `TrackingManager`: UTM, tracking (same list as the `Normalizer`), canonical/og URLs, `alternateUrl`/`hreflang` with path, query or subdomain strategies |
| M. Templates | ✅ | Full RFC 6570 levels 1–4, verified against all §3.2 examples. `expand` (RFC), `fill` (strict), `interpolate` (`:name`), `UrlKitBuilder::template()` |
| N. Asset helpers | ✅ | `AssetManager` with configurable asset, CDN and storage bases and directories; `versioned()` is path-traversal safe |
| O. Protocol helpers | ✅ | `ProtocolManager`: validated `mailto`, `tel`, `sms`, `whatsapp`, `telegram`, `ftp`, `ws`/`wss`, and `deepLink` (dangerous schemes refused) |
| P. Signed URLs | ✅ | `SignatureManager`: HMAC-SHA256, `hash_equals`, canonical payload, key rotation, parameter-pollution rejection, injectable clock |
| Q. Collections | ✅ | Immutable `UrlKitCollection` (`map`, `filter`, `unique`, `sort`, `groupByDomain`, …) and `ExtractionManager` (URLs, emails, domains, replace/remove) |
| R. Network diagnostics | ✅ | `NetworkManager` (`isReachable`, `httpStatus`, `responseHeaders`, `redirectChain`, `finalURL`); explicit only. Every hop goes through `checkResolved()`, is pinned, verified after connecting, and follows redirects manually. `CurlTransport` (default) and `GuzzleTransport` (optional) |
| §7 Fluent `UrlKitBuilder` | ✅ | Complete, including `template()`, `isSafe()` and `checkSecurity()` |
| §11 Integrations | ✅ | Native, Laravel (`LaravelURLResolver`, auto-discovered `URLKitServiceProvider`, publishable `config/urlkit.php`) and Symfony (`SymfonyURLResolver`). The core needs no framework: verified by running the core with only URLKit's autoloader. The documented Symfony `services.yaml` and subscriber are loaded from `docs/symfony.md` into a real container (`SymfonyWiringTest`), and the documented Blade example renders through the global `UrlKit` alias. Tested against Laravel 12 + Symfony 7.4 (PHP 8.2) and Laravel 13 + Symfony 8.1 (PHP 8.5) |
| §13 Documentation | ✅ | `README.md`, `CONTRIBUTING.md` and 18 guides. The `Docs` test suite executes every example, rejects documented methods that do not exist, requires the static, fluent and collection references to list every public method, and checks every relative link and `#anchor`. Framework wiring blocks marked `no-test` are executed by the integration tests instead, except the standard Laravel `bootstrap/providers.php`/`config/app.php` snippets |
| PSR-12 | ✅ | Enforced by `phpcs.xml.dist` (PHP_CodeSniffer, PSR-12) on every PHP file, in `composer check` and CI. Brought to 0 errors and 0 warnings: 12 errors (class braces, multi-line conditions, an enum in a test file, a file header) and 551 lines over 120 characters. Long lines were wrapped by a token-based script whose output was verified token-for-token against the original (only whitespace and trailing commas changed); 29 lines (strings, regexes, docblocks, `foreach` lists) were rewritten by hand |
| §14 CI and release | 🟡 | `.github/workflows/ci.yml` (quality on PHP 8.2; tests on 8.2–8.5; lowest dependencies; without intl; Windows; Symfony 6.4 LTS without Laravel; coverage with a 95% gate), Dependabot for actions, `SECURITY.md`, first-release `CHANGELOG.md`, `.github/release-notes/v1.0.0.md`. Linted with actionlint 1.7.7 and replayed locally where possible; **not yet run on GitHub** (nothing is committed or pushed). See the release checklist |

### D. Architecture review

The brief's layout is kept, with these deliberate changes:

1. **Added `Support/Syntax`.** This is the single home of the RFC 3986 grammar. Both the parser and the `with*()` methods validate through it, so a string and a component-built URL accept exactly the same input. Without it, the grammar would be duplicated.
2. **Value objects own the semantics; managers are thin.** `URLQuery`, for example, implements add/set/merge/remove. `QueryManager` (string in, string out) and `UrlKitBuilder` will delegate to it. This satisfies "shared business logic" structurally.
3. **Components are stored exactly as written** (percent-encoded). Null means absent and `''` means empty. Nothing is normalized implicitly, which is what lets `equals()` (exact) and `equivalent()` (normalized) be distinguished honestly.
4. **`Support/Arr` and `Support/Str` are not created yet.** Nothing needs them so far, and empty helper classes are avoided.
5. **Planned additions:** `Support/PublicSuffixList` for registrable-domain extraction (§G), and a separately namespaced, optional network inspector for §R.
6. **Static API naming conflicts** need a decision in Phase 5:
   - `UrlKit::map/filter/sort/unique` (§Q) would be ambiguous on a URL class. Proposal: these live on `UrlKitCollection`, and `UrlKit::extract*()` returns one.
   - `isLoopback()` (§C and §K) and `removeDotSegments()` (§E and §H) will each have a single implementation.

### E. Composer dependency compatibility review

| PHP | PHPUnit | Testbench (Laravel) | Result |
|---|---|---|---|
| 8.2 | 11.5 (12 needs ≥ 8.3) | 10 (L12) | ✅ tested, lowest and highest |
| 8.3 / 8.4 / 8.5 | 12.x | 10 (L12), 11 (L13, needs ≥ 8.3) | ✅ 8.5 tested locally; 8.3/8.4 in CI |

- **Laravel 11 is not installable for testing:** every 11.x release (up to 11.57.1) is affected by
  security advisories without an 11.x fix, so Composer's `block-insecure` refuses it. Testbench `^9`
  was removed from `require-dev` and the docs claim Laravel 12 and 13 only. URLKit itself does not
  require Laravel, so it still installs in Laravel 11 applications; that combination is just untested.
- **The security block also raises other floors:** the lowest installable versions are PHPUnit 11.5.50,
  Guzzle 7.15.2, Laravel 12.71 and Symfony 6.4.50 (`http-foundation`), so `--prefer-lowest` tests those.
- **Symfony 6.4 LTS** cannot be installed together with Laravel 12+ (which needs Symfony 7+). It is
  tested in a separate CI job without Laravel; the Laravel tests are their own `Laravel` suite for that.
- `guzzlehttp/guzzle` is now a direct `require-dev` (it only arrived through Laravel before, while
  two test files use it directly).

- Resolved locally on PHP 8.5.4: PHPUnit 12.5.45, Testbench 11.3.0 (Laravel 13.43), PHPStan 2.3.7, PHP-CS-Fixer 3.95.32, HttpFoundation 8.1.11.
- **Change:** added `symfony/http-foundation: ^6.4 || ^7.0 || ^8.0` to `require-dev` only, for the Symfony adapter tests. Runtime `require` is still just `php ^8.2`.
- PHP-CS-Fixer warns when run on a newer PHP than the 8.2 floor, so CI runs the quality job on 8.2. PHPStan must run there too: on PHP 8.4+ it sees the real `CURLOPT_PREREQFUNCTION`/`CURLOPT_PROTOCOLS_STR` constants, on 8.2 `constant()` is `mixed`. That difference hid 7 level-max errors until Phase 13; they were fixed with `Support\CurlOptions`.
- `ext-intl` stays optional. Without it, Unicode hosts raise `URLException::missingExtension()` instead of producing wrong results.
- The `mbstring` polyfill comes in transitively for dev, so tests cannot prove the core works without mbstring. A source scan confirms there are no `mb_*` calls in `src/`.

### F. Security risk assessment

| Risk | Mitigation | Status |
|---|---|---|
| CRLF / header injection, null bytes | Parser rejects all ASCII control characters and whitespace; exception messages escape them | ✅ tested |
| Host confusion (`trusted@evil`, `evil#@trusted`, `\` tricks) | RFC-exact authority split; backslash rejected | ✅ tested |
| Numeric IPv4 aliases (`2130706433`, `0x7f.1`, `127.1`) used for SSRF bypass | `IPAddress::normalize()` decodes them as WHATWG clients do; validators classify the decoded address | ✅ tested |
| `javascript:`, `data:`, `vbscript:`, `file:` | Default-deny scheme allowlist (`http`, `https`); obfuscated variants are rejected by the parser | ✅ tested (15 schemes) |
| Open redirect via `//evil.com`, `///evil.com` | `isSafeRedirect()`: host-less references, or http(s) to the base host or allowlisted hosts; empty authority counts as a host | ✅ tested (23 payloads) |
| Private, loopback, link-local and reserved IPs, including IPv4-mapped/compatible IPv6 (`::ffff:127.0.0.1`), NAT64 and 6to4 | `IPAddress::classify()` plus the policy `PrivateNetwork` rule; CIDR matching also checks embedded IPv4 | ✅ tested (34 SSRF targets) |
| DNS rebinding / TOCTOU | `checkResolved()` resolves all A/AAAA records; transports pin with `CURLOPT_RESOLVE`, disable proxies, and verify the peer IP after connecting (`CURLINFO_PRIMARY_IP` / Guzzle `primary_ip`), failing closed | ✅ tested against a local server: a `.test` name only works through pinning; a peer outside the vetted set throws |
| Signed URL tampering, replay | HMAC-SHA256, `hash_equals`, expiry inside the signed payload, 32-byte minimum key, canonical payload, rejection of repeated or bracketed `signature`/`expires` | ✅ 24 tampering attacks tested |
| IDN homographs | `withUnicodeHosts(false)` rejects Unicode and punycode hosts; no Spoofchecker dependency | ✅ tested; limitation documented |
| Credential leakage | Passwords are never included in exception messages | ✅ tested |
| ReDoS / PCRE limits | **Bug found in Phase 8:** the grammar pattern `(?:[class]\|%XX)*` exhausted PCRE's backtracking stack at about 9 KB, so valid URLs were rejected. Replaced with two linear scans; the bracket-key pattern was made possessive | ✅ regression tests at 200 KB and 20,000-level keys |
| Query parameter pollution | Repeated keys preserved; `toArray()` uses last-wins like `$_GET`; documented | ✅ |

### G. Prioritized roadmap

1. ✅ **Phase 2:** contracts, exceptions, grammar (`Syntax`), tooling.
2. ✅ **Phase 3:** `Parser`, `Encoder`, all five value objects.
3. ✅ **Phase 4:** core services (plus the PSL, pulled forward from Phase 7).
   - `Builder`: RFC 3986 §5.2 `resolve`, `join`, `relative`.
   - `Normalizer`: safe defaults only. Lowercase scheme and host, remove default port, remove dot segments, normalize encoding. **No query sorting unless explicitly requested.**
   - `Validator`, plus thin `QueryManager`, `PathManager` and `DomainManager`.
4. ✅ **Phase 5:** `UrlKit` static class (sections A–H), `NativeURLResolver`, `Services`/`Config`.
5. ✅ **Phase 6:** immutable `UrlKitBuilder` sharing the same services. Comparison was pulled forward from Phase 7. Immutability and API parity are proven by tests.
6. ⬜ **Phase 7:** remaining gaps only (comparison and PSL are already done). Review the A–I facade against the brief, and consider `UrlKitCollection` groundwork.
7. ✅ **Phase 8:** `SecurityManager`, policies, open redirects, SSRF with explicit DNS and pinning, sanitization, `docs/security.md`.
8. ✅ **Phase 9:** templates (full RFC 6570), collections and extraction, slugs, signed URLs, and protocol, asset and SEO helpers.
9. ✅ **Phase 10:** Laravel and Symfony resolvers, Laravel provider and config, `Config::fromArray()`, SSRF-safe network diagnostics with curl and Guzzle transports.
10. ✅ **Phase 11:** PHP 8.2 verified; property-based tests; no-extension fallback test; independent core and security reviews, with every reproduced finding fixed and covered by a regression test (see below).
11. ✅ **Phase 12:** documentation with executed examples.
12. 🟡 **Phase 13:** CI workflow and release documents done and verified locally. Remaining: the first GitHub run, then the release itself (see the release checklist); both need the maintainer's approval.

---

## Design decisions (binding for later phases)

- **Parsing is strict and literal.** `example.com/path` is a relative path, not a host. Nothing is guessed or repaired. Malformed input throws `InvalidURLException`.
- **Query semantics follow WHATWG `URLSearchParams`.** `add` appends, while `set` replaces all occurrences at the first position. Nested arrays use PHP bracket rules without `parse_str()` key mangling.
- **Path segment indexes are 1-based** (Laravel convention). Negative indexes count from the end.
- **`Domain` never guesses the registrable domain.** `tld()` is the last label, documented as different from the public suffix.
- **Origins compare normalized** scheme, host (punycode, no trailing dot) and effective port.
- **Services take `string|Stringable|URLComponents` and return `URLComponents`.** The static facade converts to strings; `UrlKitBuilder` wraps the result. There is no second implementation.
- **`normalize()` vs `canonicalize()`.** `normalize()` applies only RFC 3986 §6 transformations that never change the resource. `canonicalize()` adds punycode, duplicate-slash collapsing, tracking-parameter removal, empty `?` removal and fragment removal. Query sorting is opt-in in both.
- **`relative()` compares authorities exactly**, so `resolve(base, relative(target, base))` reproduces the target byte for byte. Normalize both URLs first for equivalence.
- **Validators never throw.** Unparseable input returns `false`/`null`. `isValid()` means an absolute URL with a real hostname for web schemes; `isValidReference()` accepts any RFC 3986 reference.
- **`isHTTP()` means exactly `http`.** `isSecure()` means https, wss or ftps.
- **Domain terms:** `extractDomain()`/`extractRootDomain()` return the registrable domain; `extractTLD()` returns the last label; `extractPublicSuffix()` returns the PSL suffix. `compareDomain()`/`isSameDomain()` compare registrable domains, and `isSameHost()` compares exact hosts.
- **Public Suffix List:** the unmodified upstream `.dat` (MPL-2.0) plus a compiled ASCII `.php` array ship in `resources/`. Refresh both with `composer psl:update`. PRIVATE rules are included by default, as browsers do. The README credits the PSL and its license.
- **Static API:** collection operations (`map`, `filter`, `sort`, `unique`, ...) live on `UrlKitCollection`; `UrlKit::extract*()` returns one.
- **Facade conventions:** mutators return strings; component getters return components as written (encoded); `segments()`, `filename()` and `getQuery()` return decoded values; predicates never throw.
- **Facade state:** the only static state is one `Services` reference, which can be swapped (`useServices()`, `setResolver()`) and is reset with `useServices(null)`.
- **`to()` vs `absolute()`:** `to('/x')` appends under the application root, including its base path (Laravel `url()->to()`). `absolute('/x')` resolves like a browser, so `/x` goes to the host root.
- **`host()` vs `hostname()` vs `domain()`:** `host()` is the host as written; `hostname()` is normalized; `domain()` is the registrable domain.
- **Path ambiguity is handled in one place.** `URLComponents::withPath()`/`withHost(null)` prefix `/.` (for a `//` path with no host) or `./` (for a colon in the first relative segment). They never produce a URL that re-parses differently.
- **`UrlKitBuilder`** is a `final readonly` class wrapping `URLComponents` plus the `Services` it was created with. Every transformation returns `new self`. `ImmutabilityTest` has a reflection guard that fails when a new builder-returning method lacks an immutability case. `ApiParityTest` asserts that static and fluent calls agree across 28 operations and 6 URL shapes.
- **Builder `withoutQuery()`:** with no arguments it removes the whole query; with keys it removes those parameters (the brief's example `withoutQuery(['sort'])`).
- **Builder conditionals** follow Laravel's `Conditionable`: `when()`/`unless()` callbacks may return `null` to keep the builder; `pipe()` returns any value; `transform()` and `through()` require a builder back.
- **Comparison:** `equals()` is exact; `equivalent()` means equal after `normalize()` (with opt-in `ignoreQueryOrder`/`ignoreFragment`). `contains()`/`startsWith()`/`endsWith()` are plain string tests, documented as not security checks. In `matches()`, `*` never crosses `/ ? # @` and `**` matches anything, which blocks host-confusion bypasses. `diff()` masks passwords.
- **Security layering:** `Validator` checks syntax only; `SecurityManager::check()` checks policy with no network access and reports every violation; `checkResolved()` is the only DNS-using method. Tests assert, through a recording fake resolver, that ordinary checks never resolve names.
- **Policy semantics:** `allowedHosts: null` means any host, while `[]` means none. Host patterns (`example.com`, `*.example.com` for subdomains only, IP, CIDR) are validated at construction. The blocklist is checked before the allowlist.
- **`sanitizeURL()`** strips credentials (rather than rejecting) and fails closed: anything the strict parser cannot accept after trimming and encoding becomes the fallback. Backslashes are encoded, never converted to `/`.
- **`Builder::to()`** is the single implementation of "path under a base URL". It is used by `UrlKit::to()` and every asset helper.
- **Templates:** `expand()` follows RFC 6570 exactly (undefined variables vanish); `fill()` is the strict variant; `interpolate()` never touches `scheme://authority`, so `https:` and `:8080` are not placeholders.
- **Signed URL payload:** `normalize()` minus fragment and signature, with the query sorted. Equivalent URLs verify; every semantic change fails. `isExpired()`/`expireAt()` never imply validity.
- **Assets:** developer-supplied paths are encoded (`my file.pdf` becomes `my%20file.pdf`); absolute URLs are parsed strictly and returned as they are. Base fallback order: cdnUrl, then assetUrl, then root. `storage()` defaults to `<base>/storage`.
- **Root-relative resolution:** `absolute()`, `canonicalUrl()` and `openGraphUrl()` resolve against `root + '/'`, so relative references stay under the application's base path.
- **Framework resolvers validate their output:** every value goes through `NativeURLResolver::webURL()`, so a rejected Host can only produce `null`. This guards against Symfony's behavior of throwing on the first `getHost()` and returning `""` afterwards (found and fixed in Phase 10).
- **Laravel:** services are resolved per call (Octane-safe). The static class is `UrlKit`, not `URL`, so it never clashes with Laravel's `URL` facade; package discovery registers a global `UrlKit` alias. `previous()` returns `null` instead of Laravel's root fallback.
- **Config arrays:** `Config::fromArray()`/`SecurityPolicy::fromArray()` reject unknown keys and wrong types; `''` means unset (unset environment variables); comma-separated strings become lists.
- **Transports** must never follow redirects, must connect only to the vetted addresses, must allow only http(s), and must verify the peer address after connecting. Guzzle runs on an explicit `CurlHandler` (Guzzle 8 uses its stream handler for `stream => true`, which ignores curl options), and bodies are skipped by aborting in `on_headers`.
- **Transport tests** use the PHP built-in server on `127.0.0.1` (no internet) and skip cleanly if it cannot start.
- **Network tests:** tests that may touch DNS are in the `network` PHPUnit group, which is excluded by default (`vendor/bin/phpunit --group network`).
- **`NativeURLResolver` security:** the Host header is validated; `X-Forwarded-*` headers are used only with `trustForwardedHeaders: true`; a configured `root` overrides scheme, host and port for every generated URL (recommended in production); the Referer is returned only if it is a valid http(s) URL.

## Phase 11 review findings

Two independent reviewers saw only the code and the brief. Every finding below was reproduced
before fixing and has a regression test (`tests/Security/ReviewFindingsTest.php`,
`tests/Unit/ReviewFindingsTest.php`).

| Severity | Finding | Fix |
|---|---|---|
| High | Unicode digits/dots (`１２７.０.０.１`, `169。254。169。254`) bypassed every IP rule | UTS #46 mapping before IP parsing (WHATWG order); fail closed without intl |
| High | Connection URL host differed from the pinned name (trailing dot, transitional IDN), so curl could resolve it itself | Connection URL built from the pinned name; peer verified before sending on PHP 8.4+ (proven by a request log) |
| Medium | Usernames/tokens and passwords of unparseable URLs leaked into messages | Whole userinfo masked; C1 and U+2028/9 escaped |
| Medium | `toArray()` threw an uncaught `\Error` (`a[PHP_INT_MAX]=1&a[]=2`) | Unappendable values skipped |
| Medium | `relative()` wrong for non-hierarchical URLs | Exact checks; target returned when not expressible |
| Medium | Quadratic dot-segment removal (DoS) | Linear algorithm, differential-tested against the RFC transcription |
| Medium | `?` at the start of a query was stripped | `URLQuery::fromString()` takes the component as written |
| Medium | `normalizePath()` wrong order, touched relative paths | RFC 3986 §6.2.2 order; absolute paths only |
| Low | C1/bidi controls accepted in IRIs; `compareQuery`/`equivalent` disagreed; `canonicalize()` threw on reg-names; `interpolate()` misread `mailto:`; slug separator escaping | Fixed individually |
| Hardening | IPv6 outside 2000::/3, SIIT, more special-use names, encoded C1, sanitize backslash/entity, signed dot segments, deep-link denylist, `mailto` quoting, `websocket` host input, `versioned()` NUL | Fixed individually |
| Documented | Ports are integers (`:080` becomes `:80`) | Stated in `URLComponents` and the docs |

Also found in Phase 11 itself:

- property tests found the `canonicalize()` ordering bug and the `relative()` scheme-case bug;
- the 8.2 run found the transport tests were silently skipped;
- the no-extension test showed that the earlier "without intl" run had been satisfied by Symfony
  polyfills;
- the first coverage run (PCOV, after the rename) showed that the fail-closed SSRF branch for
  Unicode hosts without intl had never executed: the no-extension probe did not call a security
  check. It now does, and a mutation that removes the guard makes the test fail
  (`１２７.０.０.１` would otherwise pass as safe). Config options given a scalar where a list
  belongs, and Unicode wildcard/exception PSL rules, were also untested and now are.

## Quality gates (last run 2026-11-22 after Phase 13, PHP 8.5.4 and PHP 8.2.12)

| Gate | Result |
|---|---|
| `composer validate --strict` | ✅ valid |
| `composer analyse` (PHPStan level max, `phpVersion: 80200`) | ✅ no errors on PHP 8.5.4 **and** PHP 8.2.12, no baseline, no ignores |
| `composer format:check` | ✅ 0 files to fix (PHP 8.5.4 and 8.2.12) |
| `composer lint` (PHP_CodeSniffer 4.0.4, PSR-12) | ✅ 0 errors, 0 warnings in all PHP files (`src/`, `tests/`, `bin/`, `config/`, `resources/`) |
| `composer test` | ✅ 1,923 tests, 118,063 assertions on PHP 8.5.4 **and** PHP 8.2.12 (PHPUnit 12.5 / 11.5), none skipped; plus 1 opt-in `network` group test (real DNS), passing |
| PHP 8.2, lowest dependencies | ✅ 1,923 tests (Laravel 12.71, Testbench 10.0, PHPUnit 11.5.50, Guzzle 7.15.2) |
| PHP 8.2 without intl | ✅ 1,918 tests, 14 skipped (they require intl); Symfony's IDN polyfill in use |
| PHP 8.2, Symfony 6.4 LTS without Laravel | ✅ 1,912 tests, 1 skipped (the Laravel config file needs `env()`); Symfony 6.4.49/6.4.50 |
| Coverage (PCOV 1.0.12, PHP 8.2) | 97.60% lines (3,452/3,537; the totals grew because PSR-12 wrapping spreads statements over more lines); CI gate 95%. Below 100%: `NativeDNSResolver` (real DNS is opt-in by design), the PHP 8.4+ pre-send peer check (cannot run on 8.2), defensive `catch` blocks, and intl-less branches covered out of process by the no-extension probe |
| Installation | ✅ `composer require` into a fresh project (path repository): installs `himelali/urlkit` and **no other package**; PSR-4 autoloading, static, fluent, immutability, collection, bundled PSL and security checks pass under `php -n` (no extensions) |
| CI workflow | ✅ actionlint 1.7.7: no findings. ⬜ not yet run on GitHub |
| Property tests | ✅ seeds 7, 2026, 31337, 424242, 9001 (about 460,000 generated checks) |

## Release checklist (1.0.0)

Steps marked 🔒 publish something and need the maintainer's explicit approval.

1. Review the working tree. Nothing has been committed yet (`main`, no commits).
2. 🔒 Commit, create `github.com/himelali/urlkit`, and push `main`.
3. In the repository settings, enable **private vulnerability reporting** (`SECURITY.md` points to it).
4. Wait for a green CI run on GitHub. This is the first run of PHP 8.3/8.4, Linux and the real
   Windows runner; fix anything it finds before tagging.
5. Check the distributed archive: `git archive HEAD | tar -t` must contain `src/`, `config/`,
   `resources/`, `composer.json`, `LICENSE`, `README.md`, `CHANGELOG.md`, `SECURITY.md`,
   `CONTRIBUTING.md`, and no `tests/`, `docs/`, `bin/`, `.github/` or `vendor/`.
6. Refresh the Public Suffix List (`composer psl:update`) and update the snapshot date in the changelog.
   Confirm `UrlKit::VERSION` is the version being released (`VersionTest` checks it against the
   release notes, the changelog and the branch alias). For later releases: bump `VERSION`, add
   `.github/release-notes/vX.Y.Z.md`, and update `extra.branch-alias` on a new major version.
7. In `CHANGELOG.md`, rename `## [Unreleased]` to `## [1.0.0] - YYYY-MM-DD`, add an empty
   `## [Unreleased]` above it, and update the links at the bottom.
8. 🔒 Tag and push: `git tag -a v1.0.0 -m "Himelali URLKit 1.0.0"` then `git push origin v1.0.0`.
9. 🔒 Create the GitHub release from `v1.0.0` with `.github/release-notes/v1.0.0.md` as the body.
10. 🔒 Submit `https://github.com/himelali/urlkit` at packagist.org/packages/submit, then enable the
    GitHub hook (Packagist → package → Settings) so new tags are picked up automatically.
11. Verify: `composer require himelali/urlkit` in a fresh project and run a smoke test.

## Pre-release development log

Everything below happened before the first release and is kept for maintainers. Users see the
first-release entry in `CHANGELOG.md` instead, because these fixes and changes never shipped.

#### Added

- Strict RFC 3986 parser (`Managers\Parser`) with documented accepted and rejected input.
- Immutable value objects: `URLComponents`, `URLQuery`, `URLPath`, `Domain`, `Origin`.
- Component-aware percent-encoding (`Managers\Encoder`) that never double-encodes.
- Contracts: `URLInterface`, `URLResolverInterface`.
- Exception hierarchy rooted at `Exceptions\URLException`.
- PHPUnit, PHPStan (level max) and PHP-CS-Fixer configuration.
- Core services: `Builder` (build, RFC 3986 resolve, join, relative), `Normalizer` (safe `normalize()`
  and opinionated `canonicalize()`; no default query sorting), `Validator`, `QueryManager`,
  `PathManager` and `DomainManager`.
- `Support\IPAddress`: WHATWG IPv4 notation decoding and IANA special-purpose range classification,
  including IPv4 embedded in IPv6 (mapped, compatible, NAT64, 6to4).
- `Support\PublicSuffixList` with a bundled snapshot of the Public Suffix List (2026-11-21, MPL-2.0)
  and `composer psl:update` to refresh it.
- `UrlKit` static API for URL information, creation and manipulation, validation, query, path,
  encoding, domain and normalization operations. All methods delegate to shared services.
- `Integrations\Native\NativeURLResolver`: request URLs from `$_SERVER` with Host-header
  validation, opt-in trusted proxy headers and an optional fixed application root.
- `Support\Services` (shared service container) and `Support\Config`.
- Plain-input setters on `Builder` (`withPath`, `withQuery`, `withFragment`, `withCredentials`, ...).
- `UrlKitBuilder`: immutable fluent API with factories, export, getters, setters, query, path,
  normalization, validation, conditional (`when`, `unless`, `tap`, `pipe`, `transform`, `through`)
  and comparison methods. `UrlKit::make()` returns one.
- `Managers\ComparisonManager` and the static comparison API: `equals`, `equivalent`, `contains`,
  `startsWith`, `endsWith`, `matches`, `comparePath`, `compareOrigin`, `compareQuery`, `diff`.
- `Services::requireRoot()`.
- Security layer: `Managers\SecurityManager`, `Security\SecurityPolicy` (strict defaults;
  `forOutboundRequests()`, `forLinks()` and `forRedirects()` presets), `Security\SecurityResult`
  and `Security\Violation`.
- Static security API: `checkURL`, `isSafeURL`, `safeURL`, `assertSafeURL`, `checkResolved`,
  `isAllowedScheme`, `isAllowedHost`, `isBlockedHost`, `sanitizeURL`, `isPrivateHost`,
  `isPublicHost`, `validateIPAddress`, `isSafeRedirect`, `safeRedirect`; and
  `UrlKitBuilder::isSafe()`/`checkSecurity()`.
- Explicit DNS checks: `Contracts\DNSResolverInterface` and `Integrations\Native\NativeDNSResolver`;
  `SecurityManager::curlResolveEntries()` for connection pinning.
- `Support\IPAddress::isValidCidr()` and `inCidr()`.
- `docs/security.md`.
- Templates: `ValueObjects\URLTemplate` (RFC 6570 levels 1–4) and `Managers\TemplateManager`;
  `UrlKit::template`, `compile`, `expand`, `fill`, `interpolate`, `extractPlaceholders`,
  `hasPlaceholder`; `UrlKitBuilder::template()`.
- Signed URLs: `Managers\SignatureManager`; `UrlKit::generateSignedURL`, `verifySignature`,
  `temporary`, `isExpired`, `expireAt`, `generateToken`.
- Slugs: `Managers\SlugManager`; `UrlKit::slug`, `slugify`, `sanitize`, `unslug`, `isSlug`,
  `transliterate`, `slugToTitle`.
- SEO and tracking: `Managers\TrackingManager`; `UrlKit::canonicalUrl`, `openGraphUrl`, `alternateUrl`,
  `hreflang`, `addUTM`, `getUTM`, `removeUTM`, `stripTracking`, `addTracking`, `getTracking`.
- Assets: `Managers\AssetManager`; `UrlKit::asset`, `secureAsset`, `image`, `file`, `media`, `storage`,
  `public`, `cdn`, `versioned`, `withCacheBuster`.
- Protocols: `Managers\ProtocolManager`; `UrlKit::mailto`, `tel`, `sms`, `whatsapp`, `telegram`, `ftp`,
  `websocket`, `secureWebsocket`, `deepLink`.
- Collections: `UrlKitCollection` and `Managers\ExtractionManager`; `UrlKit::collect`, `extract`,
  `extractAll`, `extractFirst`, `extractEmails`, `extractDomains`, `replaceURLs`, `removeURLs`,
  `validateAll`, `normalizeAll`.
- Laravel integration: `Integrations\Laravel\LaravelURLResolver`, auto-discovered
  `URLKitServiceProvider` and a publishable `config/urlkit.php` (`--tag=urlkit-config`).
- Auto-discovered global `UrlKit` alias for Laravel (`extra.laravel.aliases`).

- Symfony integration: `Integrations\Symfony\SymfonyURLResolver`.
- `Support\Config::fromArray()` and `Security\SecurityPolicy::fromArray()` for framework
  configuration, with strict validation.
- Network diagnostics: `Managers\NetworkManager`, `Contracts\HttpTransportInterface`,
  `Integrations\Native\CurlTransport`, `Integrations\Guzzle\GuzzleTransport`, `Network\HttpResponse`,
  `Network\ConnectionTarget`; `UrlKit::isReachable`, `httpStatus`, `responseHeaders`, `redirectChain`,
  `finalURL`. New `Config` options: `httpTransport`, `maxRedirects`, `httpTimeout`.
- `SecurityManager::connectionTarget()`.
- `docs/laravel.md`, `docs/symfony.md`.
- `Builder::to()`. New `Config` options: `signingKey`, `previousSigningKeys`, `assetUrl`, `cdnUrl`,
  `storageUrl`, `publicPath`, `assetDirectories`.
- `Support\IPAddress::uts46()`.
- Complete documentation: `README.md`, `CONTRIBUTING.md` and 18 guides in `docs/`. Every example is
  executed by the new `Docs` test suite, which also rejects documented methods that do not exist
  and requires the API references to list every public method.
- Property-based tests, a no-extension fallback test (run without intl, mbstring or polyfills), and
  regression tests for every finding of an independent code and security review.
- Integration tests that execute the documented Symfony `services.yaml`/subscriber wiring and the
  Laravel Blade alias example straight from the documentation.

#### Renamed

- The public classes are `UrlKit`, `UrlKitBuilder` and `UrlKitCollection` (during development:
  `URL`, `URLBuilder` and `URLCollection`), so the static class does not clash with Laravel's `URL`
  facade. There is no `URL` alias. The namespace stays `Himelali\URLKit`.
#### Security

- SSRF: hosts written with Unicode digits or dots (`１２７.０.０.１`, `169。254。169。254`,
  `０ｘ７ｆ.１`), which browsers and libcurl map to IPv4 addresses (UTS #46), passed `check()` and
  `isSafeURL()`. IP detection, classification and host patterns now apply the same mapping. Without
  `ext-intl`, Unicode hosts fail the check.
- SSRF/DNS rebinding: the URL handed to the transports kept the host as written (`host.` with a
  trailing dot, or a Unicode name the client maps differently) while the pin used the normalized
  name, so curl could resolve the name itself. The connection URL now uses exactly the pinned name.
  On PHP 8.4+ the transports also verify the peer before the request is sent
  (`CURLOPT_PREREQFUNCTION`).
- Credentials leaked into exception messages: usernames (often tokens) and passwords of URLs that
  could not be parsed. Messages now mask the whole userinfo and escape C1 controls and U+2028/U+2029.
- Hardening:
  - IPv6 outside `2000::/3` and SIIT (`::ffff:0:0:0/96`) are not public;
  - `.localdomain`, `.onion`, `.alt`, `.in-addr.arpa` and `.ip6.arpa` count as non-public;
  - encoded C1 controls and line separators are rejected;
  - `sanitizeURL()` refuses backslashes in the authority and HTML entities before the scheme;
  - signed URLs reject dot segments;
  - more dangerous deep-link schemes are refused (`ms-msdt`, `search-ms`, ...);
  - `mailto()` refuses quoted local parts;
  - `websocket()` validates host-only input;
  - `versioned()` handles NUL bytes.

#### Changed

- `URLComponents::withPath()` and `withHost(null)` now keep paths unambiguous: they prefix `/.` or
  `./` instead of throwing. This replaces separate guards in `Builder` and `Normalizer`.
- `UnsafeURLException` now carries the list of `Violation`s.
- `URLQuery::fromString()` takes the query component as written: a leading `?` is part of the first
  key (`http://x/??a=1` has the key `?a`). User-facing setters still accept a leading `?`.
- C1 control characters, bidi formatting characters, U+2028/U+2029 and U+FEFF are rejected in URLs
  (RFC 3987).
- `PathManager::normalizePath()`/`cleanPath()` normalize percent-encoding before removing dot
  segments, and leave dot segments in relative paths alone (like `normalize()`).
- `Builder::relative()` compares schemes exactly and returns the target unchanged when no relative
  reference can reproduce it.
- `ComparisonManager::equivalent(ignoreQueryOrder: true)` and `compareQuery(ignoreOrder: true)` use
  the same ordering.

#### Fixed

- Long valid URLs (around 9 KB and up) were rejected as invalid, because a backtracking grammar
  pattern exhausted PCRE's limits. Validation now uses linear scans.
- `URLQuery::toArray()` threw an uncaught `\Error` for `a[9223372036854775807]=1&a[]=2`, so even
  predicates threw.
- Dot-segment removal was quadratic (1 MB of path took over 6 seconds); it is now linear and
  verified against the literal RFC 3986 algorithm.
- `canonicalize()` was not idempotent when dot segments met duplicate slashes, and threw for
  reg-name hosts that `isValid()` accepts.
- `relative()` returned references that resolved elsewhere for non-hierarchical URLs and
  case-differing schemes.
- `interpolate()` treated the text after `mailto:`/`tel:`/`urn:` as a placeholder.
- Slug separators containing a backslash were altered.

#### Removed

- `PathManager::removeDotSegments()`, which duplicated `Normalizer::removeDotSegments()` with
  different edge-case behavior.
