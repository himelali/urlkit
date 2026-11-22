<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLQuery;
use Stringable;

/**
 * Query operations on whole URLs.
 *
 * All semantics are defined by URLQuery (see its documentation); this service applies them to a
 * URL and returns a new URLComponents. When the last parameter is removed, the "?" is removed too.
 *
 * @throws InvalidURLException from every method when the URL cannot be parsed
 */
final class QueryManager
{
    public function toQuery(string|Stringable|URLComponents $url): URLQuery
    {
        return URLComponents::from($url)->toQuery();
    }

    /**
     * A parameter value; bracket notation reads nested values ("filter[color]").
     */
    public function get(string|Stringable|URLComponents $url, string $key, mixed $default = null): mixed
    {
        return $this->toQuery($url)->get($key, $default);
    }

    /**
     * All parameters as a (nested) array, like $_GET.
     *
     * @return array<array-key, mixed>
     */
    public function all(string|Stringable|URLComponents $url): array
    {
        return $this->toQuery($url)->toArray();
    }

    /**
     * @param string|array<array-key, mixed> $key
     */
    public function add(string|Stringable|URLComponents $url, string|array $key, mixed $value = null): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->add($key, $value));
    }

    /**
     * @param string|array<array-key, mixed> $key
     */
    public function set(string|Stringable|URLComponents $url, string|array $key, mixed $value = null): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->set($key, $value));
    }

    /**
     * @param string|array<array-key, mixed> $key
     */
    public function update(string|Stringable|URLComponents $url, string|array $key, mixed $value = null): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->update($key, $value));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function merge(string|Stringable|URLComponents $url, array $parameters): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->merge($parameters));
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    public function replace(string|Stringable|URLComponents $url, array $parameters): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->replace($parameters));
    }

    /**
     * @param string|list<string> $keys
     */
    public function remove(string|Stringable|URLComponents $url, string|array $keys): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->remove($keys));
    }

    /**
     * Removes the whole query, including the "?".
     */
    public function clear(string|Stringable|URLComponents $url): URLComponents
    {
        return URLComponents::from($url)->withoutQuery();
    }

    public function has(string|Stringable|URLComponents $url, string $key): bool
    {
        return $this->toQuery($url)->has($key);
    }

    public function count(string|Stringable|URLComponents $url): int
    {
        return $this->toQuery($url)->count();
    }

    /**
     * @return list<string>
     */
    public function keys(string|Stringable|URLComponents $url): array
    {
        return $this->toQuery($url)->keys();
    }

    /**
     * @return list<mixed>
     */
    public function values(string|Stringable|URLComponents $url): array
    {
        return $this->toQuery($url)->values();
    }

    /**
     * The raw query string without "?", or "" when there is none.
     */
    public function queryString(string|Stringable|URLComponents $url): string
    {
        return URLComponents::from($url)->query() ?? '';
    }

    /**
     * @param list<string> $keys
     */
    public function only(string|Stringable|URLComponents $url, array $keys): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->only($keys));
    }

    /**
     * @param list<string> $keys
     */
    public function except(string|Stringable|URLComponents $url, array $keys): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->except($keys));
    }

    /**
     * @param callable(mixed $value, string $key): bool $callback
     */
    public function filter(string|Stringable|URLComponents $url, callable $callback): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->filter($callback));
    }

    /**
     * @param (callable(string $a, string $b): int)|null $comparator
     */
    public function sort(string|Stringable|URLComponents $url, ?callable $comparator = null): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->sort($comparator));
    }

    public function rename(string|Stringable|URLComponents $url, string $from, string $to): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->rename($from, $to));
    }

    public function toggle(string|Stringable|URLComponents $url, string $key, mixed $value = null): URLComponents
    {
        return $this->apply($url, static fn (URLQuery $q): URLQuery => $q->toggle($key, $value));
    }

    /**
     * @param callable(URLQuery): URLQuery $operation
     */
    private function apply(string|Stringable|URLComponents $url, callable $operation): URLComponents
    {
        $components = URLComponents::from($url);
        $query = $components->toQuery();
        $result = $operation($query);

        // A no-op leaves the URL byte-for-byte unchanged (including an empty "?" or "&&").
        return $result->equals($query) ? $components : $components->withQuery($result);
    }
}
