<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLPath;
use Stringable;

/**
 * Path operations on whole URLs.
 *
 * Path semantics are defined by URLPath; this service applies them to a URL and returns a new
 * URLComponents. Note that a URL with a host always has an empty path or one starting with "/",
 * so removeLeadingSlash() and trimPath() keep the leading slash on such URLs (RFC 3986 section 3.3).
 *
 * Segment arguments ($search, $segment) are plain, decoded text and match whole segments only.
 *
 * @throws InvalidURLException from every method when the URL cannot be parsed
 */
final class PathManager
{
    public function __construct(private readonly Encoder $encoder = new Encoder())
    {
    }

    public function toPath(string|Stringable|URLComponents $url): URLPath
    {
        return URLComponents::from($url)->toPath();
    }

    public function appendPath(string|Stringable|URLComponents $url, string ...$paths): URLComponents
    {
        return $this->apply($url, static function (URLPath $path) use ($paths): URLPath {
            foreach ($paths as $part) {
                $path = $path->append($part);
            }

            return $path;
        });
    }

    /**
     * Alias of appendPath().
     */
    public function addPath(string|Stringable|URLComponents $url, string ...$paths): URLComponents
    {
        return $this->appendPath($url, ...$paths);
    }

    public function prependPath(string|Stringable|URLComponents $url, string $path): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => $p->prepend($path));
    }

    /**
     * Removes every occurrence of a segment, or of a sequence of segments ("api/v1").
     * An integer removes the segment at that 1-based position (negative counts from the end).
     */
    public function removePath(string|Stringable|URLComponents $url, string|int $segment): URLComponents
    {
        $components = URLComponents::from($url);
        $parts = explode('/', $components->path());

        if (is_int($segment)) {
            $positions = $this->segmentPositions($parts);
            $index = $segment > 0 ? $segment - 1 : count($positions) + $segment;
            if ($segment === 0 || !isset($positions[$index])) {
                return $components;
            }
            array_splice($parts, $positions[$index], 1);

            return $components->withPath(self::joinParts($parts, $components->path()));
        }

        return $this->replaceSequence($components, $segment, null);
    }

    /**
     * Replaces every occurrence of a segment (or sequence, "api/v1") with another path.
     * "/api/v1/users" with replacePath('v1', 'v2') gives "/api/v2/users".
     */
    public function replacePath(string|Stringable|URLComponents $url, string $search, string $replace): URLComponents
    {
        return $this->replaceSequence(URLComponents::from($url), $search, $replace);
    }

    /**
     * RFC-safe path normalization: percent-encoding normalized, then dot segments removed from
     * absolute paths. The identified resource does not change.
     */
    public function normalizePath(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => self::normalized($p));
    }

    /**
     * Opinionated tidy-up: normalizePath() plus duplicate slashes collapsed and the trailing slash
     * removed (except for the root "/"). This may change the resource on some servers.
     */
    public function cleanPath(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static function (URLPath $p): URLPath {
            $clean = self::normalized($p->withoutDuplicateSlashes());

            return $clean->value() === '/' ? $clean : $clean->withoutTrailingSlash();
        });
    }

    /**
     * RFC 3986 section 6.2.2 order: decode escaped unreserved characters ("%2E" is "."), then remove
     * dot segments. Like normalize(), dot segments are only removed from absolute paths: on a
     * relative path ("../a") they are part of its meaning.
     */
    private static function normalized(URLPath $path): URLPath
    {
        $path = $path->withNormalizedEncoding();

        return $path->isAbsolute() ? $path->withoutDotSegments() : $path;
    }

    /**
     * Removes leading and trailing slashes (the leading one is kept when the URL has a host).
     */
    public function trimPath(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => new URLPath(trim($p->value(), '/')));
    }

    /**
     * @return list<string> Decoded, non-empty segments
     */
    public function segments(string|Stringable|URLComponents $url): array
    {
        return $this->toPath($url)->segments();
    }

    /**
     * 1-based segment; negative indexes count from the end.
     */
    public function segment(string|Stringable|URLComponents $url, int $index, ?string $default = null): ?string
    {
        return $this->toPath($url)->segment($index, $default);
    }

    public function depth(string|Stringable|URLComponents $url): int
    {
        return $this->toPath($url)->depth();
    }

    public function contains(string|Stringable|URLComponents $url, string $needle): bool
    {
        return $this->toPath($url)->contains($needle);
    }

    public function startsWith(string|Stringable|URLComponents $url, string $prefix): bool
    {
        return $this->toPath($url)->startsWith($prefix);
    }

    public function endsWith(string|Stringable|URLComponents $url, string $suffix): bool
    {
        return $this->toPath($url)->endsWith($suffix);
    }

    public function addLeadingSlash(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => $p->withLeadingSlash());
    }

    public function removeLeadingSlash(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => $p->withoutLeadingSlash());
    }

    public function addTrailingSlash(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => $p->withTrailingSlash());
    }

    public function removeTrailingSlash(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, static fn (URLPath $p): URLPath => $p->withoutTrailingSlash());
    }

    /**
     * Encodes characters not allowed in a path (e.g. spaces, Unicode); existing escapes are kept.
     */
    public function encodePath(string|Stringable|URLComponents $url): URLComponents
    {
        return $this->apply($url, fn (URLPath $p): URLPath => new URLPath($this->encoder->encodePath($p->value())));
    }

    /**
     * The decoded path for display ("%2F" stays encoded). Returns a string, not a URL,
     * because a decoded path is generally not a valid URL component.
     */
    public function decodePath(string|Stringable|URLComponents $url): string
    {
        return $this->toPath($url)->decoded();
    }

    /**
     * @param callable(URLPath): URLPath $operation
     */
    private function apply(string|Stringable|URLComponents $url, callable $operation): URLComponents
    {
        $components = URLComponents::from($url);

        return $components->withPath($operation($components->toPath())->value());
    }

    /**
     * Indexes (in the raw "/"-split list) of the non-empty segments.
     *
     * @param list<string> $parts
     *
     * @return list<int>
     */
    private function segmentPositions(array $parts): array
    {
        return array_keys(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private function replaceSequence(URLComponents $components, string $search, ?string $replace): URLComponents
    {
        $needle = array_values(array_filter(explode('/', $search), static fn (string $s): bool => $s !== ''));
        if ($needle === []) {
            return $components;
        }

        $parts = explode('/', $components->path());
        $replacement = $replace === null
            ? []
            : array_values(
                array_filter(
                    explode('/', $this->encoder->encodePath($replace)),
                    static fn (string $s): bool => $s !== '',
                ),
            );

        $result = [];
        $count = count($parts);
        $length = count($needle);

        for ($i = 0; $i < $count;) {
            $window = array_map(rawurldecode(...), array_slice($parts, $i, $length));
            if ($window === $needle) {
                array_push($result, ...$replacement);
                $i += $length;
                continue;
            }
            $result[] = $parts[$i];
            $i++;
        }

        return $components->withPath(self::joinParts($result, $components->path()));
    }

    /**
     * Joins "/"-split parts; an absolute path whose segments were all removed becomes "/".
     *
     * @param list<string> $parts
     */
    private static function joinParts(array $parts, string $originalPath): string
    {
        $path = implode('/', $parts);

        return $path === '' && str_starts_with($originalPath, '/') ? '/' : $path;
    }
}
