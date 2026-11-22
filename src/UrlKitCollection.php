<?php

declare(strict_types=1);

namespace Himelali\URLKit;

use ArrayIterator;
use Countable;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\ValueObjects\URLComponents;
use IteratorAggregate;
use JsonSerializable;
use Stringable;
use Traversable;

/**
 * Immutable, ordered collection of URLs. Every item is a UrlKitBuilder, so the whole fluent API is
 * available per item; every operation returns a new collection.
 *
 * @implements IteratorAggregate<int, UrlKitBuilder>
 */
final readonly class UrlKitCollection implements Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @param list<UrlKitBuilder> $items
     */
    private function __construct(
        private array $items,
        private Services $services,
    ) {
    }

    /**
     * @param iterable<string|Stringable|URLComponents|UrlKitBuilder> $urls
     *
     * @throws InvalidURLException when an item is not a valid URL reference
     */
    public static function make(iterable $urls = [], ?Services $services = null): self
    {
        $services ??= UrlKit::services();
        $items = [];
        foreach ($urls as $url) {
            $items[] = UrlKitBuilder::from($url, $services);
        }

        return new self($items, $services);
    }

    /**
     * Transforms each URL; the callback must return a URL.
     *
     * @param callable(UrlKitBuilder, int): (string|Stringable|URLComponents) $callback
     */
    public function map(callable $callback): self
    {
        $items = [];
        foreach ($this->items as $index => $item) {
            $items[] = UrlKitBuilder::from($callback($item, $index), $this->services);
        }

        return new self($items, $this->services);
    }

    /**
     * Keeps URLs for which the callback returns true. Without a callback, keeps valid absolute URLs.
     *
     * @param (callable(UrlKitBuilder, int): bool)|null $callback
     */
    public function filter(?callable $callback = null): self
    {
        $callback ??= static fn (UrlKitBuilder $url): bool => $url->isValid();
        $items = [];
        foreach ($this->items as $index => $item) {
            if ($callback($item, $index)) {
                $items[] = $item;
            }
        }

        return new self($items, $this->services);
    }

    /**
     * Removes duplicates, keeping the first occurrence. By default URLs are compared after
     * normalize(), so "HTTPS://Example.com" and "https://example.com/" are duplicates.
     */
    public function unique(bool $normalized = true): self
    {
        $seen = [];
        $items = [];
        foreach ($this->items as $item) {
            $key = $normalized ? $item->normalize()->toString() : $item->toString();
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $items[] = $item;
            }
        }

        return new self($items, $this->services);
    }

    /**
     * Stable sort; by default by URL string.
     *
     * @param (callable(UrlKitBuilder, UrlKitBuilder): int)|null $comparator
     */
    public function sort(?callable $comparator = null): self
    {
        $comparator ??= static fn (UrlKitBuilder $a, UrlKitBuilder $b): int => strcmp($a->toString(), $b->toString());
        $items = $this->items;
        usort($items, $comparator);

        return new self($items, $this->services);
    }

    /**
     * Groups by registrable domain (hostname for IPs and similar; "" for URLs without a host).
     *
     * @return array<string, self>
     */
    public function groupByDomain(): array
    {
        $groups = [];
        foreach ($this->items as $item) {
            $groups[$item->domain() ?? $item->hostname() ?? ''][] = $item;
        }

        return array_map(fn (array $items): self => new self($items, $this->services), $groups);
    }

    /**
     * Whether every URL is a valid absolute URL (optionally with an allowed scheme). True when empty.
     *
     * @param list<string>|null $schemes
     */
    public function validateAll(?array $schemes = null): bool
    {
        foreach ($this->items as $item) {
            if (!$item->isValid($schemes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string>|null $schemes
     */
    public function valid(?array $schemes = null): self
    {
        return $this->filter(static fn (UrlKitBuilder $url): bool => $url->isValid($schemes));
    }

    /**
     * @param list<string>|null $schemes
     */
    public function invalid(?array $schemes = null): self
    {
        return $this->filter(static fn (UrlKitBuilder $url): bool => !$url->isValid($schemes));
    }

    public function normalizeAll(): self
    {
        return $this->map(static fn (UrlKitBuilder $url): UrlKitBuilder => $url->normalize());
    }

    /**
     * Unique registrable domains (or hostnames) in order of first appearance.
     *
     * @return list<string>
     */
    public function domains(): array
    {
        return array_map(strval(...), array_keys($this->groupByDomain()));
    }

    /**
     * @param self|iterable<string|Stringable|URLComponents|UrlKitBuilder> $urls
     */
    public function merge(self|iterable $urls): self
    {
        $other = $urls instanceof self ? $urls->items : self::make($urls, $this->services)->items;

        return new self([...$this->items, ...$other], $this->services);
    }

    public function first(): ?UrlKitBuilder
    {
        return $this->items[0] ?? null;
    }

    public function last(): ?UrlKitBuilder
    {
        return $this->items === [] ? null : $this->items[count($this->items) - 1];
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    /**
     * @return list<UrlKitBuilder>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * @return list<string>
     */
    public function toArray(): array
    {
        return array_map(static fn (UrlKitBuilder $url): string => $url->toString(), $this->items);
    }

    /**
     * @return list<string>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return ArrayIterator<int, UrlKitBuilder>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }
}
