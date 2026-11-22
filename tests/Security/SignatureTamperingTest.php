<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Security;

use Himelali\URLKit\Managers\SignatureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every modification of a signed URL must invalidate it.
 */
final class SignatureTamperingTest extends TestCase
{
    private const KEY = 'tamper-key-0123456789-abcdefghijklmnopqrstuvwxyz';
    private const NOW = 1_800_000_000;
    private const ORIGINAL = 'https://example.com/files/report.pdf?user=42&download=1';

    private static function manager(?string $key = null): SignatureManager
    {
        return new SignatureManager($key ?? self::KEY, clock: static fn (): int => self::NOW);
    }

    private static function signed(): string
    {
        return self::manager()->temporary(self::ORIGINAL, 3600)->toString();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function signatureAndRest(): array
    {
        $signed = self::signed();
        preg_match('/signature=([0-9a-f]{64})/', $signed, $m);

        return [$m[1], $signed];
    }

    /**
     * @return iterable<string, array{callable(string, string): string}>
     */
    public static function tamperings(): iterable
    {
        yield 'change parameter value' => [static fn (string $url): string => str_replace('user=42', 'user=43', $url)];
        yield 'add parameter' => [static fn (string $url): string => $url . '&admin=1'];
        yield 'add parameter at start' => [static fn (string $url): string => str_replace('?', '?admin=1&', $url)];
        yield 'remove parameter' => [static fn (string $url): string => str_replace('download=1&', '', $url)];
        yield 'change path' => [static fn (string $url): string => str_replace('report.pdf', 'secret.pdf', $url)];
        yield 'path traversal' => [
            static fn (string $url): string => str_replace('/files/report.pdf', '/files/../admin/report.pdf', $url),
        ];
        yield 'change host' => [static fn (string $url): string => str_replace('example.com', 'evil.com', $url)];
        yield 'add subdomain' => [static fn (string $url): string => str_replace('example.com', 'a.example.com', $url)];
        yield 'change scheme' => [static fn (string $url): string => str_replace('https://', 'http://', $url)];
        yield 'add port' => [static fn (string $url): string => str_replace('example.com', 'example.com:8443', $url)];
        yield 'extend expiry' => [
            static fn (string $url): string => preg_replace('/expires=\d+/', 'expires=9999999999', $url) ?? '',
        ];
        yield 'remove expiry' => [static fn (string $url): string => preg_replace('/&?expires=\d+/', '', $url) ?? ''];
        yield 'duplicate expiry' => [static fn (string $url): string => $url . '&expires=9999999999'];
        yield 'duplicate signature' => [static fn (string $url, string $sig): string => $url . '&signature=' . $sig];
        yield 'bracket signature pollution' => [
            static fn (string $url, string $sig): string => $url . '&signature[x]=1',
        ];
        yield 'bracket expiry pollution' => [static fn (string $url): string => $url . '&expires[]=9999999999'];
        yield 'remove signature' => [
            static fn (string $url): string => preg_replace('/&?signature=[0-9a-f]+/', '', $url) ?? '',
        ];
        yield 'empty signature' => [static fn (string $url, string $sig): string => str_replace($sig, '', $url)];
        yield 'truncated signature' => [
            static fn (string $url, string $sig): string => str_replace($sig, substr($sig, 0, 63), $url),
        ];
        yield 'uppercase signature' => [
            static fn (string $url, string $sig): string => str_replace($sig, strtoupper($sig), $url),
        ];
        yield 'flipped character' => [
            static fn (string $url, string $sig): string => str_replace(
                $sig,
                ($sig[0] === 'a' ? 'b' : 'a') . substr($sig, 1),
                $url,
            ),
        ];
        yield 'signature from another url' => [
            static fn (string $url, string $sig): string => str_replace(
                $sig,
                hash_hmac('sha256', 'https://example.com/other', self::KEY),
                $url,
            ),
        ];
        yield 'unsigned value in signature slot' => [
            static fn (string $url, string $sig): string => str_replace($sig, str_repeat('0', 64), $url),
        ];
        yield 'malformed url' => [static fn (string $url): string => str_replace('https://', 'https:// ', $url)];
    }

    #[DataProvider('tamperings')]
    public function testTamperedUrlsAreRejected(callable $tamper): void
    {
        [$signature, $url] = self::signatureAndRest();
        self::assertTrue(self::manager()->verify($url), 'Sanity check: the original verifies.');

        self::assertFalse(self::manager()->verify($tamper($url, $signature)));
    }

    public function testWrongKeyIsRejected(): void
    {
        self::assertFalse(self::manager('another-key-0123456789-abcdefghijklmnopqrstuvwxyz')->verify(self::signed()));
    }

    public function testExpiredUrlsCannotBeRevived(): void
    {
        $manager = new SignatureManager(self::KEY, clock: static fn (): int => self::NOW + 7200);

        self::assertFalse($manager->verify(self::signed()));
    }

    public function testComparisonIsConstantTime(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(SignatureManager::class))->getFileName());

        self::assertStringContainsString('hash_equals(', $source);
        self::assertDoesNotMatchRegularExpression(
            '/\$signature\s*===|===\s*\$signature/',
            $source,
            'Signatures must never be compared with ===.',
        );
    }
}
