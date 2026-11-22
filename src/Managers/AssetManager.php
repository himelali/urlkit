<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Stringable;

/**
 * Asset URLs.
 *
 * Bases (each falls back to the next): cdnUrl to assetUrl to the application root. Storage uses
 * storageUrl, or "<assetUrl or root>/storage" (the Laravel "public" disk convention). public()
 * always uses the application root. Absolute asset URLs are returned unchanged.
 *
 * Every method takes the application root as $root (the facade passes the configured resolver's
 * root); it is only required when no explicit base is configured.
 */
final class AssetManager
{
    /**
     * @param array<string, string> $directories Directories used by image(), media() and file()
     */
    public function __construct(
        private readonly ?string $assetUrl = null,
        private readonly ?string $cdnUrl = null,
        private readonly ?string $storageUrl = null,
        private readonly ?string $publicPath = null,
        private readonly array $directories = ['image' => 'images', 'media' => 'media', 'file' => 'files'],
        private readonly Builder $builder = new Builder(),
    ) {
    }

    /**
     * @throws URLException when no base URL is available
     */
    public function asset(string|Stringable $path, ?string $root = null, ?bool $secure = null): string
    {
        return $this->builder->to(
            $this->assetUrl ?? $root,
            $this->reference((string) $path),
            secure: $secure,
        )->toString();
    }

    public function secureAsset(string|Stringable $path, ?string $root = null): string
    {
        return $this->asset($path, $root, true);
    }

    public function image(string $path, ?string $root = null): string
    {
        return $this->asset($this->inDirectory('image', $path), $root);
    }

    public function media(string $path, ?string $root = null): string
    {
        return $this->asset($this->inDirectory('media', $path), $root);
    }

    public function file(string $path, ?string $root = null): string
    {
        return $this->asset($this->inDirectory('file', $path), $root);
    }

    public function storage(string $path, ?string $root = null): string
    {
        $base = $this->storageUrl ?? (($this->assetUrl ?? $root) === null ? null : rtrim(
            (string) ($this->assetUrl ?? $root),
            '/',
        ) . '/storage');

        return $this->builder->to($base, $this->reference($path))->toString();
    }

    /**
     * A file in the application's public directory, always relative to the application root.
     */
    public function public(string $path, ?string $root = null): string
    {
        return $this->builder->to($root, $this->reference($path))->toString();
    }

    /**
     * A CDN URL; falls back to asset() when no CDN is configured.
     */
    public function cdn(string $path, ?string $root = null): string
    {
        return $this->builder->to($this->cdnUrl ?? $this->assetUrl ?? $root, $this->reference($path))->toString();
    }

    /**
     * asset() with a version parameter for cache busting. Without $version, the file's modification
     * time is used, which needs a configured publicPath. Paths that resolve outside publicPath are rejected.
     *
     * @throws URLException when no version can be determined
     */
    public function versioned(
        string $path,
        string|int|null $version = null,
        ?string $root = null,
        string $parameter = 'v',
    ): string {
        return $this->withCacheBuster($this->asset($path, $root), $version ?? $this->fileVersion($path), $parameter);
    }

    /**
     * Sets a cache-busting parameter ("?v=..."); without a value the current Unix time is used.
     */
    public function withCacheBuster(
        string|Stringable|URLComponents $url,
        string|int|null $value = null,
        string $parameter = 'v',
    ): string {
        $components = URLComponents::from($url);

        return $components->withQuery($components->toQuery()->set($parameter, $value ?? time()))->toString();
    }

    /**
     * Asset paths are developer-supplied file names, so they are encoded where needed
     * ("my file.pdf" becomes "my%20file.pdf"). Absolute and protocol-relative URLs are parsed strictly.
     */
    private function reference(string $path): URLComponents
    {
        if (preg_match('~^(?:[A-Za-z][A-Za-z0-9+.\-]*:|//)~', $path) === 1) {
            return URLComponents::fromString($path);
        }

        $encoder = new Encoder();

        $hash = strpos($path, '#');
        $fragment = $hash === false ? null : substr($path, $hash + 1);
        $rest = $hash === false ? $path : substr($path, 0, $hash);

        $question = strpos($rest, '?');
        $query = $question === false ? null : substr($rest, $question + 1);
        $pathPart = $question === false ? $rest : substr($rest, 0, $question);

        return (new URLComponents())
            ->withPath($encoder->encodePath($pathPart))
            ->withQuery($query === null ? null : $encoder->encodeQuery($query))
            ->withFragment($fragment === null ? null : $encoder->encodeFragment($fragment));
    }

    private function inDirectory(string $type, string $path): string
    {
        $directory = trim($this->directories[$type] ?? '', '/');

        return $directory === '' ? $path : $directory . '/' . ltrim($path, '/');
    }

    private function fileVersion(string $path): string
    {
        if ($this->publicPath === null) {
            throw new URLException(
                'versioned() needs an explicit version or a configured publicPath to read file modification times.',
            );
        }

        $root = realpath($this->publicPath);
        $relative = rawurldecode(explode('?', explode('#', $path, 2)[0], 2)[0]);
        if (str_contains($relative, "\0")) {
            throw new URLException(sprintf('The asset "%s" was not found inside the public path.', $path));
        }
        $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . ltrim($relative, '/\\'));

        if (
            $root === false || $file === false || !is_file($file)
            || !str_starts_with($file, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        ) {
            throw new URLException(sprintf('The asset "%s" was not found inside the public path.', $path));
        }

        return (string) filemtime($file);
    }
}
