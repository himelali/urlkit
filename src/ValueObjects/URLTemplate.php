<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use BackedEnum;
use Himelali\URLKit\Exceptions\URLException;
use JsonSerializable;
use Stringable;

/**
 * Immutable URI Template (RFC 6570, levels 1 to 4).
 *
 *     (new URLTemplate('https://api.example.com/users/{id}/posts{?page,sort}'))
 *         ->expand(['id' => 42, 'page' => 2]);
 *     // "https://api.example.com/users/42/posts?page=2"
 *
 * Supported: all operators (none, +, #, ., /, ;, ?, &), prefix modifiers ({var:3}), explode
 * modifiers ({list*}), lists and associative arrays. Values may be strings, integers, floats,
 * booleans ("1"/"0"), Stringable objects, backed enums and arrays of those; null and empty arrays
 * are undefined. The template is parsed and validated when the object is created.
 *
 * expand() follows the RFC: undefined variables are omitted. With $strict = true, every variable
 * in the template must be defined.
 */
final readonly class URLTemplate implements Stringable, JsonSerializable
{
    /**
     * @var array<string, array{first: string, sep: string, named: bool, ifemp: string, reserved: bool}>
     */
    private const OPERATORS = [
        '' => ['first' => '', 'sep' => ',', 'named' => false, 'ifemp' => '', 'reserved' => false],
        '+' => ['first' => '', 'sep' => ',', 'named' => false, 'ifemp' => '', 'reserved' => true],
        '#' => ['first' => '#', 'sep' => ',', 'named' => false, 'ifemp' => '', 'reserved' => true],
        '.' => ['first' => '.', 'sep' => '.', 'named' => false, 'ifemp' => '', 'reserved' => false],
        '/' => ['first' => '/', 'sep' => '/', 'named' => false, 'ifemp' => '', 'reserved' => false],
        ';' => ['first' => ';', 'sep' => ';', 'named' => true, 'ifemp' => '', 'reserved' => false],
        '?' => ['first' => '?', 'sep' => '&', 'named' => true, 'ifemp' => '=', 'reserved' => false],
        '&' => ['first' => '&', 'sep' => '&', 'named' => true, 'ifemp' => '=', 'reserved' => false],
    ];

    /** Operators reserved by RFC 6570 for future extensions. */
    private const RESERVED_OPERATORS = '=,!@|';

    /**
     * @var list<string|array{op: string, vars: list<array{name: string, prefix: ?int, explode: bool}>}>
     */
    private array $parts;

    /**
     * @throws URLException when the template is malformed
     */
    public function __construct(private string $template)
    {
        $this->parts = self::parse($template);
    }

    /**
     * Expands the template.
     *
     * @param array<string, mixed> $variables
     *
     * @throws URLException for unsupported values, prefix modifiers on composite values, or (strict)
     *                      undefined variables
     */
    public function expand(array $variables = [], bool $strict = false): string
    {
        $result = '';

        foreach ($this->parts as $part) {
            $result .= is_string($part)
                ? self::encode($part, true)
                : self::expandExpression($part['op'], $part['vars'], $variables, $strict);
        }

        return $result;
    }

    /**
     * Variable names in order of first appearance.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        $names = [];
        foreach ($this->parts as $part) {
            if (is_array($part)) {
                foreach ($part['vars'] as $spec) {
                    $names[$spec['name']] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($names));
    }

    public function hasVariable(string $name): bool
    {
        return in_array($name, $this->variables(), true);
    }

    public function toString(): string
    {
        return $this->template;
    }

    public function __toString(): string
    {
        return $this->template;
    }

    public function jsonSerialize(): string
    {
        return $this->template;
    }

    /**
     * @return list<string|array{op: string, vars: list<array{name: string, prefix: ?int, explode: bool}>}>
     */
    private static function parse(string $template): array
    {
        $parts = [];
        $offset = 0;
        $length = strlen($template);

        while ($offset < $length) {
            $open = strpos($template, '{', $offset);
            $literal = $open === false ? substr($template, $offset) : substr($template, $offset, $open - $offset);

            if (str_contains($literal, '}')) {
                throw self::malformed($template, 'unexpected "}"');
            }
            if ($literal !== '') {
                $parts[] = $literal;
            }
            if ($open === false) {
                break;
            }

            $close = strpos($template, '}', $open);
            if ($close === false) {
                throw self::malformed($template, 'unclosed "{"');
            }

            $expression = substr($template, $open + 1, $close - $open - 1);
            if (str_contains($expression, '{')) {
                throw self::malformed($template, 'nested "{"');
            }

            $parts[] = self::parseExpression($template, $expression);
            $offset = $close + 1;
        }

        return $parts;
    }

    /**
     * @return array{op: string, vars: list<array{name: string, prefix: ?int, explode: bool}>}
     */
    private static function parseExpression(string $template, string $expression): array
    {
        if ($expression === '') {
            throw self::malformed($template, 'empty expression "{}"');
        }

        $op = '';
        if (isset(self::OPERATORS[$expression[0]])) {
            $op = $expression[0];
            $expression = substr($expression, 1);
        } elseif (str_contains(self::RESERVED_OPERATORS, $expression[0])) {
            throw self::malformed($template, sprintf('the operator "%s" is reserved', $expression[0]));
        }

        $vars = [];
        foreach (explode(',', $expression) as $varspec) {
            // Possessive repetition: no backtracking, whatever the length of the name.
            // varname (RFC 6570 section 2.3), then ":max-length" (1-9999) or "*" (section 2.4).
            $pattern = '/^((?:[A-Za-z0-9_]|%[0-9A-Fa-f]{2})(?:\.?(?:[A-Za-z0-9_]|%[0-9A-Fa-f]{2}))*+)'
                . '(?::([1-9]\d{0,3})|(\*))?$/D';
            if (preg_match($pattern, $varspec, $m) !== 1) {
                throw self::malformed($template, sprintf('invalid variable "%s"', $varspec));
            }

            $vars[] = [
                'name' => $m[1],
                'prefix' => isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null,
                'explode' => isset($m[3]),
            ];
        }

        return ['op' => $op, 'vars' => $vars];
    }

    /**
     * @param list<array{name: string, prefix: ?int, explode: bool}> $specs
     * @param array<string, mixed>                                   $variables
     */
    private static function expandExpression(string $op, array $specs, array $variables, bool $strict): string
    {
        $operator = self::OPERATORS[$op];
        $reserved = $operator['reserved'];
        $parts = [];

        foreach ($specs as $spec) {
            $name = $spec['name'];
            $value = self::normalizeValue($name, $variables[$name] ?? null);

            if ($value === null) {
                if ($strict) {
                    throw URLException::invalidArgument(sprintf('The template variable "%s" is not defined.', $name));
                }
                continue;
            }

            if (is_string($value)) {
                if ($spec['prefix'] !== null) {
                    $value = self::prefix($value, $spec['prefix']);
                }
                $parts[] = $operator['named']
                    ? $name . ($value === '' ? $operator['ifemp'] : '=' . self::encode($value, $reserved))
                    : self::encode($value, $reserved);
                continue;
            }

            if ($spec['prefix'] !== null) {
                throw URLException::invalidArgument(
                    sprintf('The prefix modifier cannot be applied to the composite variable "%s".', $name),
                );
            }

            $isList = array_is_list($value);

            if (!$spec['explode']) {
                $items = [];
                foreach ($value as $key => $item) {
                    if (!$isList) {
                        $items[] = self::encode((string) $key, $reserved);
                    }
                    $items[] = self::encode($item, $reserved);
                }
                $parts[] = ($operator['named'] ? $name . '=' : '') . implode(',', $items);
                continue;
            }

            foreach ($value as $key => $item) {
                $label = $isList ? $name : self::encode((string) $key, $reserved);
                if ($operator['named'] || !$isList) {
                    $parts[] = $label . ($item === '' && $operator['named'] ? $operator['ifemp'] : '=' . self::encode(
                        $item,
                        $reserved,
                    ));
                } else {
                    $parts[] = self::encode($item, $reserved);
                }
            }
        }

        return $parts === [] ? '' : $operator['first'] . implode($operator['sep'], $parts);
    }

    /**
     * A string, a non-empty array of strings, or null for an undefined value.
     *
     * @return string|non-empty-array<array-key, string>|null
     */
    private static function normalizeValue(string $name, mixed $value): string|array|null
    {
        if (!is_array($value)) {
            return $value === null ? null : self::stringify($name, $value);
        }

        $items = [];
        foreach ($value as $key => $item) {
            if ($item !== null) {
                $items[$key] = self::stringify($name, $item);
            }
        }

        if ($items === []) {
            return null;
        }

        return array_is_list($value) ? array_values($items) : $items;
    }

    private static function stringify(string $name, mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw URLException::invalidArgument(sprintf(
                'The template variable "%s" has a value of type %s, which cannot be expanded.',
                $name,
                get_debug_type($value),
            )),
        };
    }

    /**
     * The first $length characters (not bytes) of a UTF-8 string.
     */
    private static function prefix(string $value, int $length): string
    {
        return preg_match('/^.{0,' . $length . '}/su', $value, $m) === 1 ? $m[0] : substr($value, 0, $length);
    }

    /**
     * RFC 6570 encoding: unreserved characters only, or (reserved expansion and literals)
     * unreserved and reserved characters plus existing percent-escapes.
     */
    private static function encode(string $value, bool $reserved): string
    {
        if (!$reserved) {
            return rawurlencode($value);
        }

        return preg_replace_callback(
            '/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/',
            static fn (array $m): string => rawurlencode($m[0]),
            $value,
        ) ?? $value;
    }

    private static function malformed(string $template, string $reason): URLException
    {
        return URLException::invalidArgument(sprintf('Invalid URL template "%s": %s.', $template, $reason));
    }
}
