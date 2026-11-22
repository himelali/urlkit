<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use ArrayIterator;
use BackedEnum;
use Countable;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\Support\Syntax;
use IteratorAggregate;
use JsonSerializable;
use Stringable;
use Traversable;

/**
 * Immutable, order-preserving query string.
 *
 * Semantics
 *  - The query is an ordered list of key/value pairs. Repeated keys ("a=1&a=2") are preserved.
 *  - A key without "=" ("?flag") has a null value in pairs() and "" in toArray(), like $_GET.
 *  - Keys and values are decoded like $_GET ("+" and "%20" are spaces), but keys are never mangled:
 *    unlike parse_str(), "." and " " in names are kept.
 *  - toArray() builds PHP-style nested arrays from bracket keys ("filter[a]=1", "tags[]=x").
 *    For repeated plain keys the last value wins there, exactly like $_GET; use all() for every value.
 *  - add() appends (URLSearchParams::append), set() replaces all occurrences (URLSearchParams::set).
 *  - A name matches its bracket forms: has('filter') is true for "filter[a]=1", remove('filter')
 *    removes every "filter[...]" pair.
 *  - Values: null gives a bare key ("flag"), booleans give "1"/"0", lists give "key[0]=..&key[1]=..",
 *    and empty arrays produce nothing (as http_build_query() does).
 *  - Pairs that are not modified keep their original encoding; new pairs are RFC 3986 encoded.
 *
 * @implements IteratorAggregate<array-key, mixed>
 */
final readonly class URLQuery implements Countable, IteratorAggregate, Stringable, JsonSerializable
{
    /**
     * @param list<array{0: string, 1: string|null}> $pairs Raw (percent-encoded) pairs
     */
    private function __construct(private array $pairs)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Parses a raw query component (without the "?" delimiter; a leading "?" is part of the first key).
     * Empty segments ("a=1&&b=2") are skipped.
     *
     * @throws InvalidURLException when the query contains characters that must be percent-encoded
     */
    public static function fromString(?string $query): self
    {

        if ($query === null || $query === '') {
            return new self([]);
        }

        if (!Syntax::isValidQuery($query)) {
            throw InvalidURLException::forComponent(
                'query',
                $query,
                'it contains characters that must be percent-encoded',
            );
        }

        $pairs = [];
        foreach (explode('&', $query) as $segment) {
            if ($segment === '') {
                continue;
            }

            $eq = strpos($segment, '=');
            $pairs[] = $eq === false ? [$segment, null] : [substr($segment, 0, $eq), substr($segment, $eq + 1)];
        }

        return new self($pairs);
    }

    /**
     * @param array<array-key, mixed> $parameters
     *
     * @throws URLException when a value cannot be serialized
     */
    public static function fromArray(array $parameters): self
    {
        return new self(self::encodeParameters($parameters));
    }

    /**
     * Decoded pairs in their original order.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    public function pairs(): array
    {
        $encoder = new Encoder();

        return array_map(
            static fn (array $pair): array => [
                $encoder->decodeQuery($pair[0]),
                $pair[1] === null ? null : $encoder->decodeQuery($pair[1]),
            ],
            $this->pairs,
        );
    }

    /**
     * PHP-style (nested) array, equivalent to $_GET but without key mangling.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        $result = [];

        foreach ($this->pairs() as [$key, $value]) {
            [$base, $path] = self::splitKey($key);

            if ($path === []) {
                $result[$base] = $value ?? '';
                continue;
            }

            if (!isset($result[$base]) || !is_array($result[$base])) {
                $result[$base] = [];
            }
            $ref = &$result[$base];

            $appendable = true;
            foreach ($path as $segment) {
                if (!is_array($ref)) {
                    $ref = [];
                }
                if ($segment === '') {
                    // "a[]" appends; impossible when the largest integer key is PHP_INT_MAX (PHP throws).
                    $integers = array_filter(array_keys($ref), 'is_int');
                    if ($integers !== [] && max($integers) === PHP_INT_MAX) {
                        $appendable = false;
                        break;
                    }
                    $ref[] = null;
                    $segment = array_key_last($ref);
                }
                $ref = &$ref[$segment];
            }

            if ($appendable) {
                $ref = $value ?? '';
            }
            unset($ref);
        }

        return $result;
    }

    /**
     * Reads a parameter from toArray(). Bracket notation reads nested values: get('filter[color]').
     */
    public function get(string $key, mixed $default = null): mixed
    {
        [$base, $path] = self::splitKey($key);

        $array = $this->toArray();
        if (!array_key_exists($base, $array)) {
            return $default;
        }

        $value = $array[$base];
        foreach ($path as $segment) {
            if ($segment === '' || !is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Every decoded value for an exact (decoded) key, in order. Bare keys yield null.
     *
     * @return list<string|null>
     */
    public function all(string $key): array
    {
        $values = [];
        foreach ($this->pairs() as [$name, $value]) {
            if ($name === $key) {
                $values[] = $value;
            }
        }

        return $values;
    }

    public function has(string $key): bool
    {
        foreach ($this->pairs() as [$name]) {
            if (self::keyMatches($name, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unique top-level parameter names.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->toArray()));
    }

    /**
     * @return list<mixed>
     */
    public function values(): array
    {
        return array_values($this->toArray());
    }

    /**
     * Number of top-level parameters (repeated and bracket keys count once).
     */
    public function count(): int
    {
        return count($this->toArray());
    }

    public function isEmpty(): bool
    {
        return $this->pairs === [];
    }

    /**
     * Appends parameters, keeping existing ones (repeated keys are allowed).
     *
     * @param string|array<array-key, mixed> $key
     */
    public function add(string|array $key, mixed $value = null): self
    {
        return new self([...$this->pairs, ...self::encodeParameters(self::toParameters($key, $value))]);
    }

    /**
     * Sets parameters: every existing occurrence is replaced, at the position of the first one.
     * Parameters that do not exist yet are appended.
     *
     * @param string|array<array-key, mixed> $key
     */
    public function set(string|array $key, mixed $value = null): self
    {
        $pairs = $this->pairs;

        foreach (self::toParameters($key, $value) as $name => $parameterValue) {
            $name = (string) $name;
            $replacement = self::encodeParameters([$name => $parameterValue]);
            $kept = [];
            $position = null;

            foreach ($pairs as $pair) {
                if (self::keyMatches(self::decodeKey($pair[0]), $name)) {
                    $position ??= count($kept);
                    continue;
                }
                $kept[] = $pair;
            }

            $position ??= count($kept);
            array_splice($kept, $position, 0, $replacement);
            $pairs = $kept;
        }

        return new self(array_values($pairs));
    }

    /**
     * Like set(), but only for parameters that already exist; others are ignored.
     *
     * @param string|array<array-key, mixed> $key
     */
    public function update(string|array $key, mixed $value = null): self
    {
        $existing = array_filter(
            self::toParameters($key, $value),
            fn (int|string $name): bool => $this->has((string) $name),
            ARRAY_FILTER_USE_KEY,
        );

        return $existing === [] ? $this : $this->set($existing);
    }

    /**
     * Deep-merges parameters: nested arrays are merged recursively (array_replace_recursive),
     * scalar values replace existing ones.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function merge(array $parameters): self
    {
        $current = $this->toArray();
        $merged = [];

        foreach ($parameters as $name => $value) {
            $existing = $current[$name] ?? null;
            $merged[$name] = is_array($value) && is_array($existing) ? array_replace_recursive(
                $existing,
                $value,
            ) : $value;
        }

        return $merged === [] ? $this : $this->set($merged);
    }

    /**
     * Replaces the whole query.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function replace(array $parameters): self
    {
        return self::fromArray($parameters);
    }

    /**
     * Removes parameters (including their bracket forms).
     *
     * @param string|list<string> $keys
     */
    public function remove(string|array $keys): self
    {
        $keys = (array) $keys;

        return $this->filterPairs(static function (string $name) use ($keys): bool {
            foreach ($keys as $key) {
                if (self::keyMatches($name, $key)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Keeps only the given parameters.
     *
     * @param list<string> $keys
     */
    public function only(array $keys): self
    {
        return $this->filterPairs(static function (string $name) use ($keys): bool {
            foreach ($keys as $key) {
                if (self::keyMatches($name, $key)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Removes the given parameters (alias of remove() taking a list).
     *
     * @param list<string> $keys
     */
    public function except(array $keys): self
    {
        return $this->remove($keys);
    }

    /**
     * Keeps top-level parameters for which the callback returns true.
     *
     * @param callable(mixed $value, string $key): bool $callback
     */
    public function filter(callable $callback): self
    {
        $rejected = [];
        foreach ($this->toArray() as $key => $value) {
            if (!$callback($value, (string) $key)) {
                $rejected[] = (string) $key;
            }
        }

        return $rejected === [] ? $this : $this->remove($rejected);
    }

    /**
     * Stable sort of the pairs by decoded key. Repeated keys keep their relative order.
     *
     * @param (callable(string $a, string $b): int)|null $comparator Defaults to strcmp()
     */
    public function sort(?callable $comparator = null): self
    {
        $comparator ??= strcmp(...);
        $pairs = $this->pairs;

        usort(
            $pairs,
            static fn (array $a, array $b): int => $comparator(self::decodeKey($a[0]), self::decodeKey($b[0])),
        );

        return new self($pairs);
    }

    /**
     * Renames a parameter, keeping its position, values and bracket suffixes.
     */
    public function rename(string $from, string $to): self
    {
        if ($to === '') {
            throw URLException::invalidArgument('Query parameter names cannot be empty.');
        }

        $encoder = new Encoder();
        $pairs = [];
        foreach ($this->pairs as $pair) {
            $name = self::decodeKey($pair[0]);
            if (self::keyMatches($name, $from)) {
                $pair[0] = $encoder->encodeQueryComponent($to . substr($name, strlen($from)));
            }
            $pairs[] = $pair;
        }

        return new self($pairs);
    }

    /**
     * Removes the parameter when present, otherwise sets it to the given value.
     */
    public function toggle(string $key, mixed $value = null): self
    {
        return $this->has($key) ? $this->remove($key) : $this->set($key, $value);
    }

    /**
     * Removes pairs whose value is empty ("a=" or a bare "a").
     */
    public function withoutEmptyValues(): self
    {
        return new self(
            array_values(
                array_filter($this->pairs, static fn (array $pair): bool => $pair[1] !== null && $pair[1] !== ''),
            ),
        );
    }

    /**
     * Exact equality of the serialized queries (order and encoding matter).
     */
    public function equals(self $other): bool
    {
        return $this->toString() === $other->toString();
    }

    /**
     * The raw query string without a leading "?".
     */
    public function toString(): string
    {
        return implode('&', array_map(
            static fn (array $pair): string => $pair[1] === null ? $pair[0] : $pair[0] . '=' . $pair[1],
            $this->pairs,
        ));
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return ArrayIterator<array-key, mixed>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->toArray());
    }

    /**
     * @param callable(string): bool $keep Receives the decoded key
     */
    private function filterPairs(callable $keep): self
    {
        return new self(
            array_values(array_filter($this->pairs, static fn (array $pair): bool => $keep(self::decodeKey($pair[0])))),
        );
    }

    private static function decodeKey(string $rawKey): string
    {
        return (new Encoder())->decodeQuery($rawKey);
    }

    private static function keyMatches(string $name, string $key): bool
    {
        return $name === $key || str_starts_with($name, $key . '[');
    }

    /**
     * Splits "a[b][]" into ["a", ["b", ""]]. Keys with malformed brackets are taken literally.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function splitKey(string $key): array
    {
        $open = strpos($key, '[');
        if ($open === false || $open === 0 || preg_match('/^(?:\[[^\[\]]*+\])++$/D', substr($key, $open)) !== 1) {
            return [$key, []];
        }

        preg_match_all('/\[([^\[\]]*)\]/', substr($key, $open), $matches);

        return [substr($key, 0, $open), $matches[1]];
    }

    /**
     * @param string|array<array-key, mixed> $key
     *
     * @return array<array-key, mixed>
     */
    private static function toParameters(string|array $key, mixed $value): array
    {
        return is_array($key) ? $key : [$key => $value];
    }

    /**
     * @param array<array-key, mixed> $parameters
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private static function encodeParameters(array $parameters, ?string $prefix = null): array
    {
        $encoder = new Encoder();
        $pairs = [];

        foreach ($parameters as $key => $value) {
            $name = $prefix === null ? (string) $key : $prefix . '[' . $key . ']';
            if ($name === '') {
                throw URLException::invalidArgument('Query parameter names cannot be empty.');
            }

            if (is_array($value)) {
                array_push($pairs, ...self::encodeParameters($value, $name));
                continue;
            }

            $string = self::stringify($name, $value);
            $pairs[] = [
                $encoder->encodeQueryComponent($name),
                $string === null ? null : $encoder->encodeQueryComponent($string),
            ];
        }

        return $pairs;
    }

    private static function stringify(string $name, mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_string($value) => (string) $value,
            is_float($value) && is_finite($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw URLException::invalidArgument(sprintf(
                'Query parameter "%s" has a value of type %s, which cannot be serialized.',
                $name,
                get_debug_type($value),
            )),
        };
    }
}
