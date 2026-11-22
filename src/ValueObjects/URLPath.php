<?php

declare(strict_types=1);

namespace Himelali\URLKit\ValueObjects;

use Countable;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\Support\Syntax;
use JsonSerializable;
use Stringable;

/**
 * Immutable URL path.
 *
 * The raw path is stored percent-encoded. segments() returns decoded, non-empty segments.
 * Segment indexes passed to segment() are 1-based (like Laravel's Request::segment());
 * negative indexes count from the end (-1 is the last segment).
 *
 * Text appended or prepended is encoded where necessary (existing valid escapes are kept),
 * so "my file.pdf" becomes "my%20file.pdf".
 */
final readonly class URLPath implements Countable, Stringable, JsonSerializable
{
    /**
     * @throws InvalidURLException when the path contains characters that must be percent-encoded
     */
    public function __construct(private string $path = '')
    {
        if (!Syntax::isValidPath($path)) {
            throw InvalidURLException::forComponent(
                'path',
                $path,
                'it contains characters that must be percent-encoded',
            );
        }
    }

    /**
     * Creates a path from a raw string. Characters that are not allowed in a path are encoded.
     */
    public static function fromString(string $path): self
    {
        return new self((new Encoder())->encodePath($path));
    }

    /**
     * Creates a path from plain (unencoded) segments. "/" inside a segment is encoded as %2F.
     *
     * @param list<string|int> $segments
     */
    public static function fromSegments(array $segments, bool $leadingSlash = true, bool $trailingSlash = false): self
    {
        $encoder = new Encoder();
        $path = implode(
            '/',
            array_map(static fn (string|int $s): string => $encoder->encodeSegment((string) $s), $segments),
        );

        if ($path === '') {
            return new self($leadingSlash || $trailingSlash ? '/' : '');
        }

        return new self(($leadingSlash ? '/' : '') . $path . ($trailingSlash ? '/' : ''));
    }

    public function value(): string
    {
        return $this->path;
    }

    public function isEmpty(): bool
    {
        return $this->path === '';
    }

    public function isAbsolute(): bool
    {
        return str_starts_with($this->path, '/');
    }

    public function hasLeadingSlash(): bool
    {
        return $this->isAbsolute();
    }

    public function hasTrailingSlash(): bool
    {
        return str_ends_with($this->path, '/');
    }

    /**
     * Decoded, non-empty segments: "/a//b%20c/" gives ["a", "b c"].
     *
     * @return list<string>
     */
    public function segments(): array
    {
        return array_map(rawurldecode(...), $this->rawSegments());
    }

    /**
     * Raw (still encoded), non-empty segments.
     *
     * @return list<string>
     */
    public function rawSegments(): array
    {
        return array_values(array_filter(explode('/', $this->path), static fn (string $s): bool => $s !== ''));
    }

    /**
     * 1-based segment access; negative indexes count from the end.
     */
    public function segment(int $index, ?string $default = null): ?string
    {
        $segments = $this->segments();
        $position = $index > 0 ? $index - 1 : count($segments) + $index;

        return $index !== 0 && isset($segments[$position]) ? $segments[$position] : $default;
    }

    public function firstSegment(): ?string
    {
        return $this->segments()[0] ?? null;
    }

    public function lastSegment(): ?string
    {
        $segments = $this->segments();

        return $segments === [] ? null : $segments[count($segments) - 1];
    }

    /**
     * Number of non-empty segments.
     *
     * @return int<0, max>
     */
    public function depth(): int
    {
        return count($this->rawSegments());
    }

    /**
     * @return int<0, max>
     */
    public function count(): int
    {
        return $this->depth();
    }

    /**
     * The decoded last segment, unless the path ends with "/".
     */
    public function filename(): ?string
    {
        return $this->hasTrailingSlash() ? null : $this->lastSegment();
    }

    /**
     * Extension of the filename without the dot. Dot-files (".htaccess") have no extension.
     */
    public function extension(): ?string
    {
        $filename = $this->filename();
        $dot = $filename === null ? false : strrpos($filename, '.');

        if ($filename === null || $dot === false || $dot === 0 || $dot === strlen($filename) - 1) {
            return null;
        }

        return substr($filename, $dot + 1);
    }

    /**
     * The path without its last segment and without a trailing slash: "/a/b/c.txt" gives "/a/b".
     * A path directly below the root gives "/"; a relative single segment gives "".
     */
    public function directory(): string
    {
        $path = $this->path === '/' ? '/' : rtrim($this->path, '/');
        $slash = strrpos($path, '/');

        if ($slash === false) {
            return '';
        }

        return $slash === 0 ? '/' : substr($path, 0, $slash);
    }

    /**
     * Whether the decoded path contains the given text.
     */
    public function contains(string $needle): bool
    {
        return str_contains($this->decoded(), $needle);
    }

    public function startsWith(string $prefix): bool
    {
        return str_starts_with($this->decoded(), $prefix);
    }

    public function endsWith(string $suffix): bool
    {
        return str_ends_with($this->decoded(), $suffix);
    }

    /**
     * Appends a path, joining with exactly one "/".
     */
    public function append(string $path): self
    {
        $path = (new Encoder())->encodePath($path);

        if ($path === '' || $path === '/') {
            return $path === '/' && !$this->hasTrailingSlash() ? $this->withTrailingSlash() : $this;
        }

        if ($this->path === '') {
            return new self($path);
        }

        return new self(rtrim($this->path, '/') . '/' . ltrim($path, '/'));
    }

    /**
     * Prepends a path, joining with exactly one "/". The result is absolute if either part was.
     */
    public function prepend(string $path): self
    {
        $path = (new Encoder())->encodePath($path);

        if (trim($path, '/') === '') {
            return $path === '' ? $this : $this->withLeadingSlash();
        }

        $absolute = $this->isAbsolute() || str_starts_with($path, '/');
        $joined = trim($path, '/') . ($this->path === '' || $this->path === '/' ? '' : '/' . ltrim($this->path, '/'));
        $trailing = $this->path === '' || $this->path === '/' ? str_ends_with($path, '/') : $this->hasTrailingSlash();

        return new self(($absolute ? '/' : '') . rtrim($joined, '/') . ($trailing ? '/' : ''));
    }

    public function withLeadingSlash(): self
    {
        return $this->isAbsolute() ? $this : new self('/' . $this->path);
    }

    public function withoutLeadingSlash(): self
    {
        return new self(ltrim($this->path, '/'));
    }

    public function withTrailingSlash(): self
    {
        return $this->hasTrailingSlash() ? $this : new self($this->path . '/');
    }

    public function withoutTrailingSlash(): self
    {
        return new self($this->path === '/' ? '' : rtrim($this->path, '/'));
    }

    /**
     * Collapses repeated slashes: "/a//b///c" becomes "/a/b/c".
     */
    public function withoutDuplicateSlashes(): self
    {
        return new self(preg_replace('#/{2,}#', '/', $this->path) ?? $this->path);
    }

    /**
     * Removes "." and ".." segments, with exactly the result of the RFC 3986 section 5.2.4 algorithm,
     * in linear time (a segment stack instead of repeated string copies).
     */
    public function withoutDotSegments(): self
    {
        $path = $this->path;
        if (!str_contains($path, '.')) {
            return $this;
        }

        $absolute = $path[0] === '/';
        $segments = explode('/', $absolute ? substr($path, 1) : $path);
        $last = count($segments) - 1;

        // Each output entry carries its leading "/", except the first segment of a relative path.
        $output = [];
        $leading = !$absolute; // a relative path still consuming "./" and "../" prefixes (rules A and D)

        foreach ($segments as $index => $segment) {
            if ($segment === '.' || $segment === '..') {
                if ($leading) {
                    continue;
                }
                if ($segment === '..') {
                    array_pop($output);
                }
                if ($index === $last) {
                    $output[] = '/';
                }
                continue;
            }

            $output[] = $leading ? $segment : '/' . $segment;
            $leading = false;
        }

        return new self(implode('', $output));
    }
    /**
     * Uppercases percent-escape hex digits and decodes escaped unreserved characters.
     */
    public function withNormalizedEncoding(): self
    {
        return new self((new Encoder())->normalizeEncoding($this->path));
    }

    /**
     * The path decoded for display; "%2F" stays encoded so the structure is unchanged.
     */
    public function decoded(): string
    {
        return (new Encoder())->decodePath($this->path);
    }

    public function equals(self $other): bool
    {
        return $this->path === $other->path;
    }

    public function toString(): string
    {
        return $this->path;
    }

    public function __toString(): string
    {
        return $this->path;
    }

    public function jsonSerialize(): string
    {
        return $this->path;
    }
}
