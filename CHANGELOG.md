# Changelog

All notable changes to Himelali URLKit are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

First stable release (planned as 1.0.0).

### Added

- **Static API:** `Himelali\URLKit\UrlKit` (242 methods) for URL information, creation,
  validation, query, path, encoding, domain, normalization, comparison, security, slugs, SEO and
  tracking, templates, assets, protocol links, signed URLs, collections and network diagnostics.
- **Fluent API:** `Himelali\URLKit\UrlKitBuilder`, immutable; every transformation returns a new
  instance. It uses the same services as the static API, so both always agree.
- **Collections:** `Himelali\URLKit\UrlKitCollection`, plus URL, e-mail and domain extraction
  from text.
- **Parsing:** strict and lossless RFC 3986/3987 parsing with IPv4/IPv6, credentials, Unicode (IRI)
  and internationalized domain names (UTS #46).
- **Value objects:** immutable `URLComponents`, `URLQuery`, `URLPath`, `Domain`, `Origin` and
  `URLTemplate`.
- **Query management** with WHATWG `URLSearchParams` semantics (`addQuery` appends, `setQuery`
  replaces), repeated keys and PHP-style nested arrays. The original encoding is preserved.
- **Normalization in two tiers:** RFC 3986 section 6 `normalize()`, which never changes the
  resource, and opinionated `canonicalize()` for cache keys and SEO.
- **Domains** from the bundled [Public Suffix List](https://publicsuffix.org/) (MPL-2.0), with
  `composer psl:update` to refresh it.
- **Security:**
  - default-deny `SecurityPolicy` with presets for outbound requests, links and redirects;
  - SSRF checks covering every IPv4 notation and IPv4 embedded in IPv6, and DNS checks only when
    asked for;
  - connection pinning for curl and Guzzle;
  - open-redirect protection and link sanitizing;
  - HMAC-SHA256 signed and temporary URLs with key rotation;
  - credentials are masked in every exception message.
  - The limits are documented in [docs/security.md](docs/security.md).
- **Templates:** RFC 6570 URI templates (levels 1–4) and `:name` placeholders.
- **Network diagnostics:** `isReachable`, `httpStatus`, `responseHeaders`, `redirectChain` and
  `finalURL`. They run only when explicitly called, and every redirect hop is SSRF-checked.
- **Laravel:** auto-discovered service provider, global `UrlKit` alias and a publishable
  `config/urlkit.php`.
- **Symfony:** `SymfonyURLResolver` for the `RequestStack`.
- **Version API:** `UrlKit::VERSION`, `UrlKit::version()` and `UrlKit::versionCompare()`.
- **Requirements:** PHP 8.2+ and no runtime dependencies. `ext-intl` is recommended for
  internationalized domain names.

[Unreleased]: https://github.com/himelali/urlkit/commits/main
