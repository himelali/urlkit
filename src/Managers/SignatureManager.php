<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;
use Himelali\URLKit\ValueObjects\URLPath;
use Himelali\URLKit\ValueObjects\URLQuery;
use Stringable;

/**
 * Signed and temporary (expiring) URLs with HMAC-SHA256.
 *
 * What is signed: the URL after normalize(), without its fragment (browsers never send it) and
 * without the signature parameter, with query parameters sorted by name. So "EXAMPLE.com" and
 * "example.com" are the same signed resource and parameter order does not matter, but any change
 * to the scheme, host, port, path or any parameter value invalidates the signature.
 *
 * Verification:
 *  - compares in constant time (hash_equals()) against the current key and any previous keys
 *    (key rotation);
 *  - rejects URLs where the signature or expiry parameter appears more than once (including
 *    bracket forms such as "signature[x]"), so parameter pollution cannot confuse the check;
 *  - rejects expired URLs. The expiry is part of the signed payload and cannot be extended.
 *
 * Keys must be at least 32 bytes; use generateKey() or a random string from your secret store.
 */
final class SignatureManager
{
    public const MIN_KEY_LENGTH = 32;

    private const ALGORITHM = 'sha256';

    /**
     * @param string|null          $key                Signing key; signing and verification throw without one
     * @param list<string>         $previousKeys       Keys still accepted by verification (rotation)
     * @param (Closure(): int)|null $clock              Current Unix time; defaults to time()
     */
    public function __construct(
        private readonly ?string $key = null,
        private readonly array $previousKeys = [],
        private readonly string $signatureParameter = 'signature',
        private readonly string $expiresParameter = 'expires',
        private readonly ?Closure $clock = null,
        private readonly Normalizer $normalizer = new Normalizer(),
    ) {
        foreach ([$key, ...$previousKeys] as $candidate) {
            if ($candidate !== null && strlen($candidate) < self::MIN_KEY_LENGTH) {
                throw URLException::invalidArgument(
                    sprintf('Signing keys must be at least %d bytes long.', self::MIN_KEY_LENGTH),
                );
            }
        }

        if ($signatureParameter === '' || $expiresParameter === '' || $signatureParameter === $expiresParameter) {
            throw URLException::invalidArgument(
                'The signature and expiry parameter names must be different and non-empty.',
            );
        }
    }

    /**
     * A random key suitable for signing (base64url, 256 bits by default).
     */
    public static function generateKey(int $bytes = 32): string
    {
        return self::base64Url(random_bytes(max(self::MIN_KEY_LENGTH, $bytes)));
    }

    /**
     * A cryptographically secure, URL-safe random token (base64url without padding).
     */
    public function generateToken(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw URLException::invalidArgument('Tokens must have at least 16 random bytes.');
        }

        return self::base64Url(random_bytes($bytes));
    }

    /**
     * Signs a URL. $parameters are set on the URL first; $expiration (seconds from now, an interval
     * or an absolute time) adds a signed expiry. An existing signature is replaced.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws URLException without a signing key or with an invalid expiration
     */
    public function sign(
        string|Stringable|URLComponents $url,
        array $parameters = [],
        DateTimeInterface|DateInterval|int|null $expiration = null,
    ): URLComponents {
        $components = URLComponents::from($url);
        // Signed URLs never contain dot segments, so verify() can reject any URL that does.
        $components = $components->withPath((new URLPath($components->path()))->withoutDotSegments()->value());
        $query = $components->toQuery()->remove([$this->signatureParameter, $this->expiresParameter]);

        if ($parameters !== []) {
            $query = $query->set($parameters);
        }

        if ($expiration !== null) {
            $query = $query->set($this->expiresParameter, $this->expiresAt($expiration));
        }

        $unsigned = $components->withQuery($query);

        return $unsigned->withQuery(
            $query->set($this->signatureParameter, $this->hmac($this->requireKey(), $unsigned)),
        );
    }

    /**
     * A signed URL that expires.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function temporary(
        string|Stringable|URLComponents $url,
        DateTimeInterface|DateInterval|int $expiration,
        array $parameters = [],
    ): URLComponents {
        return $this->sign($url, $parameters, $expiration);
    }

    /**
     * Whether the signature is valid (current or previous key) and the URL has not expired.
     * Malformed or tampered URLs return false.
     *
     * @throws URLException without a signing key
     */
    public function verify(string|Stringable|URLComponents $url): bool
    {
        $keys = [$this->requireKey(), ...$this->previousKeys];

        try {
            $components = URLComponents::from($url);
        } catch (InvalidURLException) {
            return false;
        }

        $query = $components->toQuery();
        $signature = $this->singleValue($query, $this->signatureParameter);
        $expires = $this->singleValue($query, $this->expiresParameter);

        if (!is_string($signature) || preg_match('/^[0-9a-f]{64}$/D', $signature) !== 1 || $expires === false) {
            return false;
        }

        // "/files/x/../a" would verify as "/files/a", but a router reading the raw request path sees
        // another path. Signed URLs never contain dot segments (also not as "%2E"): refuse them.
        $path = (new Encoder())->normalizeEncoding($components->path());
        if ((new URLPath($path))->withoutDotSegments()->value() !== $path) {
            return false;
        }

        $unsigned = $components->withQuery($query->remove($this->signatureParameter));

        $valid = false;
        foreach ($keys as $key) {
            // Check every key so the timing does not reveal which one matched.
            $valid = hash_equals($this->hmac($key, $unsigned), $signature) || $valid;
        }

        if (!$valid) {
            return false;
        }

        return $expires === null || (preg_match('/^\d{1,19}$/D', $expires) === 1 && $this->now() < (int) $expires);
    }

    /**
     * Whether the URL has an expiry that has passed. Does NOT check the signature: use verify().
     * URLs without an expiry never expire.
     */
    public function isExpired(string|Stringable|URLComponents $url): bool
    {
        $expiresAt = $this->expireAt($url);

        return $expiresAt !== null && $this->now() >= $expiresAt->getTimestamp();
    }

    /**
     * The expiry time, or null when the URL has none (or it is malformed). Does not check the signature.
     */
    public function expireAt(string|Stringable|URLComponents $url): ?DateTimeImmutable
    {
        try {
            $value = $this->singleValue(URLComponents::from($url)->toQuery(), $this->expiresParameter);
        } catch (InvalidURLException) {
            return null;
        }

        if (!is_string($value) || preg_match('/^\d{1,19}$/D', $value) !== 1) {
            return null;
        }

        return (new DateTimeImmutable())->setTimestamp((int) $value);
    }

    public function signatureParameter(): string
    {
        return $this->signatureParameter;
    }

    public function expiresParameter(): string
    {
        return $this->expiresParameter;
    }

    /**
     * The canonical payload that is signed (exposed for debugging and interoperability).
     */
    public function payload(string|Stringable|URLComponents $url): string
    {
        $normalized = $this->normalizer->normalize(URLComponents::from($url))->withoutFragment();
        $query = $normalized->toQuery()->remove($this->signatureParameter)->sort();

        return $normalized->withQuery($query)->toString();
    }

    private function hmac(string $key, URLComponents $unsigned): string
    {
        return hash_hmac(self::ALGORITHM, $this->payload($unsigned), $key);
    }

    /**
     * The single value of a parameter: null when absent, false when it is repeated or appears in
     * bracket form (parameter pollution), the decoded value otherwise ("" for a bare key).
     */
    private function singleValue(URLQuery $query, string $name): string|false|null
    {
        $values = [];
        foreach ($query->pairs() as [$key, $value]) {
            if ($key === $name || str_starts_with($key, $name . '[')) {
                if ($key !== $name) {
                    return false;
                }
                $values[] = $value ?? '';
            }
        }

        return match (count($values)) {
            0 => null,
            1 => $values[0],
            default => false,
        };
    }

    private function expiresAt(DateTimeInterface|DateInterval|int $expiration): int
    {
        if (is_int($expiration)) {
            if ($expiration <= 0) {
                throw URLException::invalidArgument('A relative expiration must be a positive number of seconds.');
            }

            return $this->now() + $expiration;
        }

        if ($expiration instanceof DateInterval) {
            return (new DateTimeImmutable())->setTimestamp($this->now())->add($expiration)->getTimestamp();
        }

        return $expiration->getTimestamp();
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function requireKey(): string
    {
        return $this->key ?? throw new URLException(
            'A signing key is required for signed URLs. Configure one with Config(signingKey: ...),'
            . ' e.g. from SignatureManager::generateKey().',
        );
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
