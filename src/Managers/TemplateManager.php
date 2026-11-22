<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use BackedEnum;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLTemplate;
use Stringable;

/**
 * URL templates.
 *
 *  - compile():     parse and validate an RFC 6570 template once, expand it many times;
 *  - expand():      RFC 6570 expansion; undefined variables are omitted, as the RFC requires;
 *  - fill():        like expand(), but every variable must be defined (throws otherwise);
 *  - interpolate(): ":name" placeholders ("/users/:id/posts/:post"), each value encoded as one
 *                   path segment; every placeholder must be defined;
 *  - extractPlaceholders(), hasPlaceholder(): inspect RFC 6570 templates.
 */
final class TemplateManager
{
    public function compile(string $template): URLTemplate
    {
        return new URLTemplate($template);
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function expand(string $template, array $variables = []): string
    {
        return $this->compile($template)->expand($variables);
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @throws URLException when a variable is missing
     */
    public function fill(string $template, array $variables): string
    {
        return $this->compile($template)->expand($variables, strict: true);
    }

    /**
     * Replaces ":name" placeholders (a letter or "_" followed by letters, digits or "_").
     * The scheme and authority ("https://host:8080") are never interpreted, so ports and
     * "scheme:" are safe. Values are encoded as a single path segment ("a/b" becomes "a%2Fb").
     *
     * @param array<string, mixed> $variables
     *
     * @throws URLException when a placeholder has no value or an unsupported value
     */
    public function interpolate(string $template, array $variables): string
    {
        $prefix = preg_match('~^[A-Za-z][A-Za-z0-9+.\-]*:(?://[^/?#]*)?~', $template, $m) === 1 ? $m[0] : '';
        $rest = substr($template, strlen($prefix));

        $result = preg_replace_callback(
            '/:([A-Za-z_][A-Za-z0-9_]*)/',
            static function (array $match) use ($variables): string {
                $name = $match[1];
                if (!array_key_exists($name, $variables) || $variables[$name] === null) {
                    throw URLException::invalidArgument(sprintf('The placeholder ":%s" has no value.', $name));
                }

                return rawurlencode(self::stringify($name, $variables[$name]));
            },
            $rest,
        );

        return $prefix . ($result ?? $rest);
    }

    /**
     * RFC 6570 variable names in order of first appearance.
     *
     * @return list<string>
     */
    public function extractPlaceholders(string $template): array
    {
        return $this->compile($template)->variables();
    }

    /**
     * Whether the template has any variable, or (with $name) that variable.
     */
    public function hasPlaceholder(string $template, ?string $name = null): bool
    {
        $variables = $this->compile($template)->variables();

        return $name === null ? $variables !== [] : in_array($name, $variables, true);
    }

    private static function stringify(string $name, mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => (string) $value,
            is_bool($value) => $value ? '1' : '0',
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw URLException::invalidArgument(
                sprintf('The placeholder ":%s" has an unsupported value of type %s.', $name, get_debug_type($value)),
            ),
        };
    }
}
