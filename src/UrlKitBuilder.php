<?php

declare(strict_types=1);

namespace Himelali\URLKit;

use Himelali\URLKit\Contracts\URLInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Immutable, fluent URL builder.
 *
 *     $url = UrlKitBuilder::make('https://example.com/products?page=1&sort=latest')
 *         ->withHost('shop.example.com')
 *         ->withPath('/api/v1/products')
 *         ->addQuery('category', 'electronics')
 *         ->setQuery('page', 2)
 *         ->withoutQuery(['sort'])
 *         ->withFragment('featured')
 *         ->normalize()
 *         ->toString();
 *
 * Every transformation returns a NEW instance; the original is never modified.
 * The builder uses the same services as the static UrlKit API (captured when it is created), so both
 * APIs always behave identically. Semantics of each method are documented on the corresponding
 * UrlKit::method().
 */
final readonly class UrlKitBuilder implements URLInterface
{
    private function __construct(
        private URLComponents $components,
        private Services $services,
    ) {
    }

    // ------------------------------------------------------------------
    // Factories
    // ------------------------------------------------------------------

    /**
     * @throws InvalidURLException
     */
    public static function make(string|Stringable $url = '', ?Services $services = null): self
    {
        return new self(URLComponents::from($url), $services ?? UrlKit::services());
    }

    /**
     * From a URL string, URLComponents, another builder, or an array of plain parts (see UrlKit::build()).
     *
     * @param string|Stringable|URLComponents|array<string, mixed> $value
     *
     * @throws InvalidURLException
     * @throws URLException for invalid build parts
     */
    public static function from(string|Stringable|URLComponents|array $value, ?Services $services = null): self
    {
        $services ??= UrlKit::services();

        if ($value instanceof self) {
            return new self($value->components, $services);
        }

        return new self(is_array($value) ? $services->builder->build($value) : URLComponents::from($value), $services);
    }

    /**
     * Expands an RFC 6570 template and wraps the result.
     *
     * @param array<string, mixed> $variables
     *
     * @throws URLException for malformed templates or unsupported values
     * @throws InvalidURLException when the expansion is not a valid URL
     */
    public static function template(string $template, array $variables = [], ?Services $services = null): self
    {
        $services ??= UrlKit::services();

        return new self(URLComponents::from($services->templates->expand($template, $variables)), $services);
    }

    /**
     * Like make(), but returns null for an invalid URL instead of throwing.
     */
    public static function parse(string|Stringable $url, ?Services $services = null): ?self
    {
        try {
            return self::make($url, $services);
        } catch (InvalidURLException) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    public function toString(): string
    {
        return $this->components->toString();
    }

    /**
     * Alias of toString().
     */
    public function value(): string
    {
        return $this->toString();
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * The URL string, so json_encode($builder) gives "\"https://...\"".
     */
    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    /**
     * Components keyed like parse_url().
     *
     * @return array{
     *     scheme: ?string,
     *     user: ?string,
     *     pass: ?string,
     *     host: ?string,
     *     port: ?int,
     *     path: string,
     *     query: ?string,
     *     fragment: ?string
     * }
     */
    public function toArray(): array
    {
        return $this->components->toArray();
    }

    /**
     * JSON of toArray().
     *
     * @throws \JsonException
     */
    public function toJson(int $flags = 0): string
    {
        return json_encode($this->toArray(), $flags | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The canonical URL string (see canonicalize()).
     */
    public function toCanonical(bool $sortQuery = false): string
    {
        return $this->services->normalizer->canonicalize($this->components, $sortQuery)->toString();
    }

    public function toComponents(): URLComponents
    {
        return $this->components;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function toQueryArray(): array
    {
        return $this->components->toQuery()->toArray();
    }

    /**
     * @return list<string>
     */
    public function toPathSegments(): array
    {
        return $this->components->toPath()->segments();
    }

    // ------------------------------------------------------------------
    // Getters
    // ------------------------------------------------------------------

    public function scheme(): ?string
    {
        return $this->components->scheme();
    }

    public function host(): ?string
    {
        return $this->components->host();
    }

    /**
     * Normalized hostname (lowercase, punycode, no trailing dot; IPv6 without brackets).
     */
    public function hostname(): ?string
    {
        return $this->services->domains->extractHostname($this->components);
    }

    public function port(bool $effective = false): ?int
    {
        return $effective ? $this->components->effectivePort() : $this->components->port();
    }

    public function path(): string
    {
        return $this->components->path();
    }

    public function query(): ?string
    {
        return $this->components->query();
    }

    public function fragment(): ?string
    {
        return $this->components->fragment();
    }

    public function username(): ?string
    {
        return $this->components->username();
    }

    public function password(): ?string
    {
        return $this->components->password();
    }

    public function authority(): ?string
    {
        return $this->components->authority();
    }

    /**
     * Normalized origin string, or null when the URL has none.
     */
    public function origin(): ?string
    {
        try {
            return $this->components->origin()?->toString();
        } catch (URLException) {
            return null;
        }
    }

    /**
     * Registrable domain (Public Suffix List).
     */
    public function domain(): ?string
    {
        return $this->services->domains->extractDomain($this->components);
    }

    /**
     * @return list<string>
     */
    public function pathSegments(): array
    {
        return $this->toPathSegments();
    }

    /**
     * Alias of pathSegments().
     *
     * @return list<string>
     */
    public function segments(): array
    {
        return $this->toPathSegments();
    }

    /**
     * 1-based decoded segment; negative indexes count from the end.
     */
    public function segment(int $index, ?string $default = null): ?string
    {
        return $this->components->toPath()->segment($index, $default);
    }

    public function filename(): ?string
    {
        return $this->components->toPath()->filename();
    }

    public function extension(): ?string
    {
        return $this->components->toPath()->extension();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function queryParameters(): array
    {
        return $this->toQueryArray();
    }

    // ------------------------------------------------------------------
    // Immutable setters
    // ------------------------------------------------------------------

    public function withScheme(?string $scheme): self
    {
        return $this->with($this->services->builder->withScheme($this->components, $scheme));
    }

    public function withHost(?string $host): self
    {
        return $this->with($this->services->builder->withHost($this->components, $host));
    }

    public function withPort(?int $port): self
    {
        return $this->with($this->services->builder->withPort($this->components, $port));
    }

    public function withoutPort(): self
    {
        return $this->withPort(null);
    }

    /**
     * Plain-text path (encoded where needed).
     */
    public function withPath(string $path): self
    {
        return $this->with($this->services->builder->withPath($this->components, $path));
    }

    /**
     * Replaces the whole query with a parameter array or query string; null removes it.
     *
     * @param string|array<array-key, mixed>|null $query
     */
    public function withQuery(string|array|null $query): self
    {
        return $this->with($this->services->builder->withQuery($this->components, $query));
    }

    public function withFragment(?string $fragment): self
    {
        return $this->with($this->services->builder->withFragment($this->components, $fragment));
    }

    public function withoutFragment(): self
    {
        return $this->with($this->components->withoutFragment());
    }

    /**
     * Plain-text credentials (encoded where needed); a null username removes them.
     */
    public function withCredentials(?string $username, ?string $password = null): self
    {
        return $this->with($this->services->builder->withCredentials($this->components, $username, $password));
    }

    public function withoutCredentials(): self
    {
        return $this->with($this->components->withoutCredentials());
    }

    // ------------------------------------------------------------------
    // Query
    // ------------------------------------------------------------------

    /**
     * Appends parameters; existing ones are kept (repeated keys allowed).
     *
     * @param string|array<array-key, mixed> $key
     */
    public function addQuery(string|array $key, mixed $value = null): self
    {
        return $this->with($this->services->queries->add($this->components, $key, $value));
    }

    /**
     * Sets parameters, replacing every existing occurrence.
     *
     * @param string|array<array-key, mixed> $key
     */
    public function setQuery(string|array $key, mixed $value = null): self
    {
        return $this->with($this->services->queries->set($this->components, $key, $value));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function mergeQuery(array $parameters): self
    {
        return $this->with($this->services->queries->merge($this->components, $parameters));
    }

    /**
     * Sets only parameters that already exist.
     *
     * @param string|array<array-key, mixed> $key
     */
    public function updateQuery(string|array $key, mixed $value = null): self
    {
        return $this->with($this->services->queries->update($this->components, $key, $value));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function replaceQuery(array $parameters): self
    {
        return $this->with($this->services->queries->replace($this->components, $parameters));
    }

    /**
     * Without arguments removes the whole query; otherwise removes the given parameters.
     *
     * @param string|list<string>|null $keys
     */
    public function withoutQuery(string|array|null $keys = null): self
    {
        return $keys === null
            ? $this->clearQuery()
            : $this->with($this->services->queries->remove($this->components, $keys));
    }

    public function clearQuery(): self
    {
        return $this->with($this->services->queries->clear($this->components));
    }

    /**
     * Whether the URL has a query, or (with $key) that parameter.
     */
    public function hasQuery(?string $key = null): bool
    {
        return $this->services->validator->hasQuery($this->components, $key);
    }

    public function getQuery(string $key, mixed $default = null): mixed
    {
        return $this->services->queries->get($this->components, $key, $default);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getQueries(): array
    {
        return $this->services->queries->all($this->components);
    }

    /**
     * @return list<string>
     */
    public function queryKeys(): array
    {
        return $this->services->queries->keys($this->components);
    }

    public function queryCount(): int
    {
        return $this->services->queries->count($this->components);
    }

    public function queryString(): string
    {
        return $this->services->queries->queryString($this->components);
    }

    /**
     * @param list<string> $keys
     */
    public function onlyQuery(array $keys): self
    {
        return $this->with($this->services->queries->only($this->components, $keys));
    }

    /**
     * @param list<string> $keys
     */
    public function exceptQuery(array $keys): self
    {
        return $this->with($this->services->queries->except($this->components, $keys));
    }

    /**
     * @param callable(mixed $value, string $key): bool $callback
     */
    public function filterQuery(callable $callback): self
    {
        return $this->with($this->services->queries->filter($this->components, $callback));
    }

    /**
     * @param (callable(string $a, string $b): int)|null $comparator
     */
    public function sortQuery(?callable $comparator = null): self
    {
        return $this->with($this->services->queries->sort($this->components, $comparator));
    }

    public function toggleQuery(string $key, mixed $value = null): self
    {
        return $this->with($this->services->queries->toggle($this->components, $key, $value));
    }

    public function renameQuery(string $from, string $to): self
    {
        return $this->with($this->services->queries->rename($this->components, $from, $to));
    }

    // ------------------------------------------------------------------
    // Path
    // ------------------------------------------------------------------

    public function appendPath(string ...$paths): self
    {
        return $this->with($this->services->paths->appendPath($this->components, ...$paths));
    }

    /**
     * Alias of appendPath().
     */
    public function addPath(string ...$paths): self
    {
        return $this->appendPath(...$paths);
    }

    public function prependPath(string $path): self
    {
        return $this->with($this->services->paths->prependPath($this->components, $path));
    }

    public function removePath(string|int $segment): self
    {
        return $this->with($this->services->paths->removePath($this->components, $segment));
    }

    public function replacePath(string $search, string $replace): self
    {
        return $this->with($this->services->paths->replacePath($this->components, $search, $replace));
    }

    public function normalizePath(): self
    {
        return $this->with($this->services->paths->normalizePath($this->components));
    }

    public function cleanPath(): self
    {
        return $this->with($this->services->paths->cleanPath($this->components));
    }

    public function trimPath(): self
    {
        return $this->with($this->services->paths->trimPath($this->components));
    }

    /**
     * Encodes characters not allowed in the path.
     */
    public function encodePath(): self
    {
        return $this->with($this->services->paths->encodePath($this->components));
    }

    /**
     * The decoded path for display ("%2F" stays encoded).
     */
    public function decodePath(): string
    {
        return $this->services->paths->decodePath($this->components);
    }

    public function addLeadingSlash(): self
    {
        return $this->with($this->services->paths->addLeadingSlash($this->components));
    }

    public function removeLeadingSlash(): self
    {
        return $this->with($this->services->paths->removeLeadingSlash($this->components));
    }

    public function addTrailingSlash(): self
    {
        return $this->with($this->services->paths->addTrailingSlash($this->components));
    }

    public function removeTrailingSlash(): self
    {
        return $this->with($this->services->paths->removeTrailingSlash($this->components));
    }

    public function pathStartsWith(string $prefix): bool
    {
        return $this->services->paths->startsWith($this->components, $prefix);
    }

    public function pathEndsWith(string $suffix): bool
    {
        return $this->services->paths->endsWith($this->components, $suffix);
    }

    public function pathContains(string $needle): bool
    {
        return $this->services->paths->contains($this->components, $needle);
    }

    public function pathDepth(): int
    {
        return $this->services->paths->depth($this->components);
    }

    // ------------------------------------------------------------------
    // Normalization
    // ------------------------------------------------------------------

    public function normalize(): self
    {
        return $this->with($this->services->normalizer->normalize($this->components));
    }

    public function canonicalize(bool $sortQuery = false): self
    {
        return $this->with($this->services->normalizer->canonicalize($this->components, $sortQuery));
    }

    public function lowercaseHost(): self
    {
        return $this->with($this->services->normalizer->lowercaseHost($this->components));
    }

    public function normalizeScheme(): self
    {
        return $this->with($this->services->normalizer->normalizeScheme($this->components));
    }

    public function removeDefaultPort(): self
    {
        return $this->with($this->services->normalizer->removeDefaultPort($this->components));
    }

    public function removeDuplicateSlashes(): self
    {
        return $this->with($this->services->normalizer->removeDuplicateSlashes($this->components));
    }

    public function removeDotSegments(): self
    {
        return $this->with($this->services->normalizer->removeDotSegments($this->components));
    }

    /**
     * Alias of withoutFragment().
     */
    public function removeFragment(): self
    {
        return $this->withoutFragment();
    }

    public function removeEmptyQuery(): self
    {
        return $this->with($this->services->normalizer->removeEmptyQuery($this->components));
    }

    public function removeEmptyParameters(): self
    {
        return $this->with($this->services->normalizer->removeEmptyParameters($this->components));
    }

    /**
     * @param list<string>|null $parameters Overrides the configured tracking parameters
     */
    public function removeTrackingParameters(?array $parameters = null): self
    {
        return $this->with($this->services->normalizer->removeTrackingParameters($this->components, $parameters));
    }

    public function removeWWW(): self
    {
        return $this->with($this->services->normalizer->removeWWW($this->components));
    }

    public function addWWW(): self
    {
        return $this->with($this->services->normalizer->addWWW($this->components));
    }

    public function normalizeEncoding(): self
    {
        return $this->with($this->services->normalizer->normalizeEncoding($this->components));
    }

    // ------------------------------------------------------------------
    // Validation (syntax only)
    // ------------------------------------------------------------------

    /**
     * @param list<string>|null $schemes
     */
    public function isValid(?array $schemes = null): bool
    {
        return $this->services->validator->isValid($this->components, $schemes);
    }

    public function isAbsolute(): bool
    {
        return $this->components->isAbsolute();
    }

    public function isRelative(): bool
    {
        return $this->components->isRelative();
    }

    public function isSecure(): bool
    {
        return $this->services->validator->isSecure($this->components);
    }

    public function isHTTP(): bool
    {
        return $this->services->validator->isHTTP($this->components);
    }

    public function isHTTPS(): bool
    {
        return $this->services->validator->isHTTPS($this->components);
    }

    /**
     * @throws URLException when $base is omitted and no application root is available
     */
    public function isExternal(string|Stringable|null $base = null): bool
    {
        return $this->services->validator->isExternal(
            $this->components,
            self::input($base ?? $this->services->requireRoot()),
        );
    }

    /**
     * @throws URLException when $base is omitted and no application root is available
     */
    public function isInternal(string|Stringable|null $base = null): bool
    {
        return $this->services->validator->isInternal(
            $this->components,
            self::input($base ?? $this->services->requireRoot()),
        );
    }

    public function isSameOrigin(string|Stringable $other): bool
    {
        return $this->services->validator->isSameOrigin($this->components, self::input($other));
    }

    public function isSameDomain(string|Stringable $other): bool
    {
        return $this->services->validator->isSameDomain($this->components, self::input($other));
    }

    public function isSameHost(string|Stringable $other): bool
    {
        return $this->services->validator->isSameHost($this->components, self::input($other));
    }

    public function hasFragment(): bool
    {
        return $this->components->hasFragment();
    }

    public function hasCredentials(): bool
    {
        return $this->components->hasCredentials();
    }

    public function hasPort(): bool
    {
        return $this->components->hasPort();
    }

    /**
     * @param string|list<string>|null $extensions
     */
    public function hasExtension(string|array|null $extensions = null): bool
    {
        return $this->services->validator->hasExtension($this->components, $extensions);
    }

    public function isLocal(): bool
    {
        return $this->services->validator->isLocal($this->components);
    }

    // ------------------------------------------------------------------
    // Security
    // ------------------------------------------------------------------

    /**
     * Whether the URL passes the security policy (default: the configured one). No network access.
     */
    public function isSafe(?SecurityPolicy $policy = null): bool
    {
        return $this->services->security->isSafeURL($this->components, $policy);
    }

    /**
     * Every policy violation of this URL.
     */
    public function checkSecurity(?SecurityPolicy $policy = null): SecurityResult
    {
        return $this->services->security->check($this->components, $policy);
    }

    // ------------------------------------------------------------------
    // Conditional and functional helpers
    // ------------------------------------------------------------------

    /**
     * Applies $callback when $condition is truthy (a callable condition receives the builder).
     * The callbacks receive the builder and the condition value and may return a builder;
     * returning null keeps the current one.
     *
     * @param (callable(self): mixed)|bool|mixed $condition
     * @param callable(self, mixed): (self|null) $callback
     * @param (callable(self, mixed): (self|null))|null $default
     */
    public function when(mixed $condition, callable $callback, ?callable $default = null): self
    {
        $value = is_callable($condition) ? $condition($this) : $condition;

        if ($value) {
            return $callback($this, $value) ?? $this;
        }

        return $default === null ? $this : ($default($this, $value) ?? $this);
    }

    /**
     * Applies $callback when $condition is falsy.
     *
     * @param (callable(self): mixed)|bool|mixed $condition
     * @param callable(self, mixed): (self|null) $callback
     * @param (callable(self, mixed): (self|null))|null $default
     */
    public function unless(mixed $condition, callable $callback, ?callable $default = null): self
    {
        $value = is_callable($condition) ? $condition($this) : $condition;

        if (!$value) {
            return $callback($this, $value) ?? $this;
        }

        return $default === null ? $this : ($default($this, $value) ?? $this);
    }

    /**
     * Calls $callback with the builder (for side effects such as logging) and returns the builder.
     *
     * @param callable(self): mixed $callback
     */
    public function tap(callable $callback): self
    {
        $callback($this);

        return $this;
    }

    /**
     * Passes the builder to $callback and returns whatever it returns.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public function pipe(callable $callback): mixed
    {
        return $callback($this);
    }

    /**
     * Passes the builder to $callback, which must return a builder.
     *
     * @param callable(self): self $callback
     *
     * @throws URLException when the callback does not return a UrlKitBuilder
     */
    public function transform(callable $callback): self
    {
        $result = $callback($this);

        if (!$result instanceof self) {
            throw URLException::invalidArgument(
                sprintf('transform() callbacks must return a UrlKitBuilder, %s returned.', get_debug_type($result)),
            );
        }

        return $result;
    }

    /**
     * Applies each callable in order, like a pipeline of transform() steps.
     *
     * @param callable(self): self ...$pipes
     *
     * @throws URLException when a step does not return a UrlKitBuilder
     */
    public function through(callable ...$pipes): self
    {
        $builder = $this;
        foreach ($pipes as $pipe) {
            $builder = $builder->transform($pipe);
        }

        return $builder;
    }

    // ------------------------------------------------------------------
    // Comparison
    // ------------------------------------------------------------------

    /**
     * Exact equality of the URLs as written.
     */
    public function equals(string|Stringable $other): bool
    {
        return $this->services->comparison->equals($this->components, self::input($other));
    }

    /**
     * Equality after normalization.
     */
    public function equivalent(
        string|Stringable $other,
        bool $ignoreQueryOrder = false,
        bool $ignoreFragment = false,
    ): bool {
        return $this->services->comparison->equivalent(
            $this->components,
            self::input($other),
            $ignoreQueryOrder,
            $ignoreFragment,
        );
    }

    /**
     * Plain string test on the URL as written (not a security check).
     */
    public function contains(string $needle): bool
    {
        return $this->services->comparison->contains($this->components, $needle);
    }

    /**
     * Plain string test on the URL as written (not a security check).
     */
    public function startsWith(string $prefix): bool
    {
        return $this->services->comparison->startsWith($this->components, $prefix);
    }

    public function endsWith(string $suffix): bool
    {
        return $this->services->comparison->endsWith($this->components, $suffix);
    }

    /**
     * Wildcard match: "*" stays within a segment, "**" matches anything.
     *
     * @param string|list<string> $patterns
     */
    public function matches(string|array $patterns): bool
    {
        return $this->services->comparison->matches($this->components, $patterns);
    }

    public function comparePath(string|Stringable $other): bool
    {
        return $this->services->comparison->comparePath($this->components, self::input($other));
    }

    public function compareQuery(string|Stringable $other, bool $ignoreOrder = false): bool
    {
        return $this->services->comparison->compareQuery($this->components, self::input($other), $ignoreOrder);
    }

    public function compareOrigin(string|Stringable $other): bool
    {
        return $this->services->comparison->compareOrigin($this->components, self::input($other));
    }

    /**
     * Component differences from this URL to $other (see UrlKit::diff()).
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws InvalidURLException
     */
    public function diff(string|Stringable $other): array
    {
        return $this->services->comparison->diff($this->components, self::input($other));
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function with(URLComponents $components): self
    {
        return new self($components, $this->services);
    }

    /**
     * Builders and URLComponents are passed through as components; other values as raw strings,
     * so predicates can return false for unparseable input instead of throwing.
     */
    private static function input(string|Stringable $value): string|URLComponents
    {
        return match (true) {
            $value instanceof self => $value->components,
            $value instanceof URLComponents => $value,
            default => (string) $value,
        };
    }
}
