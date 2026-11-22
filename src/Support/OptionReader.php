<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

use Himelali\URLKit\Exceptions\URLException;

/**
 * Typed, strict access to a configuration array. Empty strings count as "not set", because that is
 * what an unset environment variable produces in most frameworks.
 *
 * @internal
 */
final class OptionReader
{
    /**
     * @param array<array-key, mixed> $options
     * @param list<string>            $known
     *
     * @throws URLException for unknown keys
     */
    public function __construct(private readonly array $options, private readonly string $prefix, array $known)
    {
        $unknown = array_diff(array_map(strval(...), array_keys($options)), $known);
        if ($unknown !== []) {
            throw URLException::invalidArgument(sprintf(
                'Unknown %s option(s): %s. Supported: %s.',
                $prefix,
                implode(', ', $unknown),
                implode(', ', $known),
            ));
        }
    }

    public function string(string $key): ?string
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : throw $this->invalid($key, 'a string');
    }

    public function bool(string $key): ?bool
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        return is_bool($value) ? $value : throw $this->invalid($key, 'a boolean');
    }

    public function int(string $key): ?int
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) ? $value : throw $this->invalid($key, 'an integer');
    }

    public function float(string $key): ?float
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return is_int($value) || is_float($value) ? (float) $value : throw $this->invalid($key, 'a number');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function array(string $key): ?array
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        return is_array($value) ? $value : throw $this->invalid($key, 'an array');
    }

    /**
     * A list of strings; a comma-separated string is accepted too (handy for environment variables).
     *
     * @return list<string>|null
     */
    public function stringList(string $key): ?array
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = array_values(
                array_filter(array_map(trim(...), explode(',', $value)), static fn (string $s): bool => $s !== ''),
            );
        }

        if (!is_array($value)) {
            throw $this->invalid($key, 'a list of strings');
        }

        $list = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw $this->invalid($key, 'a list of strings');
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return list<int>|null
     */
    public function intList(string $key): ?array
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw $this->invalid($key, 'a list of integers');
        }

        $list = [];
        foreach ($value as $item) {
            if (!is_int($item)) {
                throw $this->invalid($key, 'a list of integers');
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return array<string, string>|null
     */
    public function stringMap(string $key): ?array
    {
        $value = $this->value($key);
        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw $this->invalid($key, 'an array of strings');
        }

        $map = [];
        foreach ($value as $name => $item) {
            if (!is_string($item)) {
                throw $this->invalid($key, 'an array of strings');
            }
            $map[(string) $name] = $item;
        }

        return $map;
    }

    private function value(string $key): mixed
    {
        $value = $this->options[$key] ?? null;

        return $value === '' ? null : $value;
    }

    private function invalid(string $key, string $expected): URLException
    {
        return URLException::invalidArgument(sprintf('The %s option "%s" must be %s.', $this->prefix, $key, $expected));
    }
}
