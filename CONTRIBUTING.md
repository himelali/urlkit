# Contributing to Himelali URLKit

Thank you for considering a contribution. Bug reports, documentation fixes and pull requests are
welcome.

## Security

**Do not report security vulnerabilities in public issues.** Follow [SECURITY.md](SECURITY.md):
use GitHub's private vulnerability reporting on
[github.com/himelali/urlkit](https://github.com/himelali/urlkit/security) and include a minimal
reproduction and the URLKit and PHP versions.

## Development setup

```bash
git clone https://github.com/himelali/urlkit.git
cd urlkit
composer install
```

Requirements: PHP 8.2+ with `ext-intl`, `ext-mbstring` and `ext-curl` for the full suite.

## Quality gates

Every pull request must pass:

```bash
composer format:check   # PHP-CS-Fixer (PSR-12 plus project rules)
composer lint           # PHP_CodeSniffer, PSR-12: no errors and no warnings
composer analyse        # PHPStan at level max, without new ignores or baseline entries
composer test           # PHPUnit
composer check          # all four
```

### Coding style

All PHP code follows [PSR-12](https://www.php-fig.org/psr/psr-12/) (which includes
[PSR-1](https://www.php-fig.org/psr/psr-1/)). `composer lint` checks every PHP file in `src/`,
`tests/`, `bin/`, `config/` and `resources/` and fails on warnings too. In practice:

- lines are at most 120 characters. Split long calls, signatures and arrays one element per
  line with a trailing comma, long conditions at their `&&`/`||` operators, and long strings
  with `.` concatenation;
- one class, interface, trait or enum per file (test fixtures go in `tests/Support/`);
- `composer format` and `composer lint:fix` fix most issues automatically.

The test suites:

| Suite | Contents |
|---|---|
| `Unit` | value objects, services, RFC example tables, property-based tests |
| `Feature` | static and fluent APIs, API parity, immutability, collections |
| `Security` | attack payloads (SSRF, open redirects, injection, signature tampering) |
| `Integration` | native and Symfony resolvers, documented Symfony wiring; curl and Guzzle transports against a local server |
| `Laravel` | the Laravel provider, resolver, alias and Blade example (separate so CI can test Symfony 6.4 without Laravel) |
| `Docs` | executes every example in `README.md` and `docs/` |

Useful options:

```bash
vendor/bin/phpunit --testsuite Security
vendor/bin/phpunit --group network           # tests that may query DNS (excluded by default)
URLKIT_PROPERTY_SEED=123 vendor/bin/phpunit --filter PropertyTest   # explore other generated inputs
php -d extension=pcov -d pcov.enabled=1 vendor/bin/phpunit --coverage-text   # line coverage (needs PCOV or Xdebug)
```

## Guidelines

- **Tests first for behavior changes.** Every public method needs meaningful tests; a bug fix needs
  a regression test that fails without the fix.
- **No suppression.** Fix PHPStan findings instead of adding `@phpstan-ignore` or casts that only
  silence the analyser.
- **One implementation.** The static `UrlKit` class and `UrlKitBuilder` delegate to the same services.
  Put logic in a service or value object, never in a facade.
- **Immutability.** Value objects and the builder are `readonly`. A new builder method that returns a
  builder must be added to `tests/Feature/ImmutabilityTest.php` (a test enforces this).
- **Strictness.** Never repair malformed input silently. Predicates (`is*`, `has*`) must not throw.
- **No new runtime dependencies.** The core must work with a plain PHP 8.2 build. Framework and HTTP
  client code belongs in `src/Integrations/`.
- **PHP 8.2 compatibility.** No typed class constants, `#[\Override]` or other 8.3+ features.
- **Documentation.** Update `docs/` with the code. Mark checked results with `// => value` and
  expected exceptions with `// throws Class`; mark examples that cannot run in isolation with
  `<!-- no-test -->`, and examples that need an extension with `<!-- requires: intl -->`. New public
  methods must appear in the API reference, and relative links must resolve (tests enforce both).
- **Changelog.** Add an entry under "Unreleased" in `CHANGELOG.md`.

## Commit messages and pull requests

Keep pull requests focused. Describe the problem, the fix, and how it is tested. Reference the
relevant RFC section when changing parsing, resolution, normalization or template behavior.

## Updating the Public Suffix List

```bash
composer psl:update
```

This downloads the list from publicsuffix.org and regenerates both files in `resources/`. Commit
both, and mention the list version in the changelog.
