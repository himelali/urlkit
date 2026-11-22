<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use DateInterval;
use DateTimeImmutable;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\SignatureManager;
use PHPUnit\Framework\TestCase;

final class SignatureManagerTest extends TestCase
{
    private const KEY = 'test-key-0123456789-abcdefghijklmnopqrstuvwxyz';
    private const NOW = 1_800_000_000;

    private function manager(?string $key = self::KEY, array $previous = [], int $now = self::NOW): SignatureManager
    {
        return new SignatureManager($key, $previous, clock: static fn (): int => $now);
    }

    public function testSignAndVerify(): void
    {
        $signed = $this->manager()->sign('https://example.com/download?file=report.pdf')->toString();

        self::assertMatchesRegularExpression(
            '~^https://example\.com/download\?file=report\.pdf&signature=[0-9a-f]{64}$~',
            $signed,
        );
        self::assertTrue($this->manager()->verify($signed));
    }

    public function testSignatureIsDeterministic(): void
    {
        $a = $this->manager()->sign('https://example.com/a?x=1')->toString();
        $b = $this->manager()->sign('https://example.com/a?x=1')->toString();

        self::assertSame($a, $b);
    }

    public function testParametersAreAddedAndSigned(): void
    {
        $signed = $this->manager()->sign('https://example.com/invite', ['team' => 7, 'role' => 'admin']);

        self::assertSame('7', $signed->toQuery()->get('team'));
        self::assertTrue($this->manager()->verify($signed));
    }

    public function testParameterOrderAndEquivalentFormsStillVerify(): void
    {
        $signed = $this->manager()->sign('https://example.com/a?x=1&y=2')->toString();
        $signature = (string) parse_url($signed, PHP_URL_QUERY);
        parse_str($signature, $q);

        self::assertTrue(
            $this->manager()->verify('https://example.com/a?y=2&x=1&signature=' . $q['signature']),
            'Order is irrelevant.',
        );
        self::assertTrue(
            $this->manager()->verify('HTTPS://EXAMPLE.com:443/a?signature=' . $q['signature'] . '&x=1&y=2'),
            'Normalized form is the same resource.',
        );
        self::assertTrue($this->manager()->verify($signed . '#fragment'), 'Fragments are never sent to the server.');
    }

    public function testResigningReplacesTheSignature(): void
    {
        $once = $this->manager()->sign('https://example.com/a');
        $twice = $this->manager()->sign($once);

        self::assertSame($once->toString(), $twice->toString());
        self::assertCount(1, $twice->toQuery()->all('signature'));
    }

    public function testTemporaryUrlsExpire(): void
    {
        $url = $this->manager()->temporary('https://example.com/a', 60)->toString();

        self::assertStringContainsString('expires=' . (self::NOW + 60), $url);
        self::assertTrue($this->manager(now: self::NOW + 59)->verify($url));
        self::assertFalse($this->manager(now: self::NOW + 60)->verify($url), 'Expired at the exact second.');
        self::assertFalse($this->manager(now: self::NOW + 59)->isExpired($url));
        self::assertTrue($this->manager(now: self::NOW + 60)->isExpired($url));
        self::assertSame(self::NOW + 60, $this->manager()->expireAt($url)?->getTimestamp());
    }

    public function testExpirationForms(): void
    {
        $m = $this->manager();

        self::assertSame(
            self::NOW + 3600,
            $m->expireAt($m->temporary('https://e.com/', new DateInterval('PT1H')))?->getTimestamp(),
        );
        self::assertSame(
            1_900_000_000,
            $m->expireAt(
                $m->temporary('https://e.com/', (new DateTimeImmutable())->setTimestamp(1_900_000_000)),
            )?->getTimestamp(),
        );
        self::assertSame(self::NOW + 5, $m->expireAt($m->sign('https://e.com/', [], 5))?->getTimestamp());
    }

    public function testNonPositiveRelativeExpirationThrows(): void
    {
        $this->expectException(URLException::class);

        $this->manager()->temporary('https://e.com/', 0);
    }

    public function testUrlsWithoutExpiryNeverExpire(): void
    {
        $url = $this->manager()->sign('https://example.com/a');

        self::assertFalse($this->manager(now: PHP_INT_MAX)->isExpired($url));
        self::assertNull($this->manager()->expireAt($url));
        self::assertTrue($this->manager(now: PHP_INT_MAX - 1)->verify($url));
    }

    public function testKeyRotation(): void
    {
        $old = 'old-key-0123456789-abcdefghijklmnopqrstuvwxyz';
        $signedWithOld = $this->manager($old)->sign('https://example.com/a');

        self::assertTrue($this->manager(self::KEY, [$old])->verify($signedWithOld));
        self::assertFalse($this->manager(self::KEY)->verify($signedWithOld));
        self::assertSame(
            $this->manager(self::KEY)->sign('https://example.com/a')->toString(),
            $this->manager(self::KEY, [$old])->sign('https://example.com/a')->toString(),
            'Signing always uses the current key.',
        );
    }

    public function testCustomParameterNames(): void
    {
        $m = new SignatureManager(
            self::KEY,
            signatureParameter: 'sig',
            expiresParameter: 'exp',
            clock: static fn (): int => self::NOW,
        );
        $url = $m->temporary('https://example.com/a', 10)->toString();

        self::assertMatchesRegularExpression('~\?exp=\d+&sig=[0-9a-f]{64}$~', $url);
        self::assertTrue($m->verify($url));
        self::assertSame('sig', $m->signatureParameter());
        self::assertSame('exp', $m->expiresParameter());
    }

    public function testPayloadIsCanonical(): void
    {
        self::assertSame(
            'https://example.com/a?a=1&b=2',
            $this->manager()->payload('HTTPS://Example.com:443/a?b=2&signature=x&a=1#frag'),
        );
    }

    public function testKeyRequirements(): void
    {
        $this->expectException(URLException::class);

        new SignatureManager('too-short');
    }

    public function testPreviousKeysAreValidatedToo(): void
    {
        $this->expectException(URLException::class);

        new SignatureManager(self::KEY, ['short']);
    }

    public function testParameterNamesMustDiffer(): void
    {
        $this->expectException(URLException::class);

        new SignatureManager(self::KEY, signatureParameter: 'x', expiresParameter: 'x');
    }

    public function testSigningWithoutKeyThrows(): void
    {
        $this->expectException(URLException::class);

        $this->manager(null)->sign('https://example.com/');
    }

    public function testVerifyingWithoutKeyThrows(): void
    {
        $this->expectException(URLException::class);

        $this->manager(null)->verify('https://example.com/?signature=x');
    }

    public function testTokensAndKeys(): void
    {
        $m = $this->manager();
        $token = $m->generateToken();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token, '32 bytes base64url without padding.');
        self::assertNotSame($token, $m->generateToken());
        self::assertSame(22, strlen($m->generateToken(16)));
        self::assertGreaterThanOrEqual(SignatureManager::MIN_KEY_LENGTH, strlen(SignatureManager::generateKey()));
        $key = SignatureManager::generateKey();
        $signed = (new SignatureManager($key))->sign('https://e.com/');

        self::assertTrue((new SignatureManager($key))->verify($signed), 'A generated key works.');
        self::assertFalse(
            (new SignatureManager(SignatureManager::generateKey()))->verify($signed),
            'Generated keys are unique.',
        );
    }

    public function testShortTokensAreRejected(): void
    {
        $this->expectException(URLException::class);

        $this->manager()->generateToken(8);
    }
}
