<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Exceptions;

use Himelali\URLKit\Exceptions\InvalidSchemeException;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Security\SecurityResult;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExceptionsTest extends TestCase
{
    public function testHierarchy(): void
    {
        self::assertInstanceOf(RuntimeException::class, new URLException());
        self::assertInstanceOf(URLException::class, new InvalidURLException());
        self::assertInstanceOf(InvalidURLException::class, new InvalidSchemeException());
        self::assertInstanceOf(URLException::class, new UnsafeURLException());
    }

    public function testFactories(): void
    {
        self::assertSame(
            'The PHP "intl" extension is required for IDN.',
            URLException::missingExtension('intl', 'IDN')->getMessage(),
        );
        self::assertSame('Bad.', URLException::invalidArgument('Bad.')->getMessage());
        self::assertSame('Invalid URL "x y": spaces.', InvalidURLException::forInput('x y', 'spaces')->getMessage());
        self::assertSame(
            'Invalid URL host "a b": bad.',
            InvalidURLException::forComponent('host', 'a b', 'bad')->getMessage(),
        );
        self::assertStringContainsString('"ht tp"', InvalidSchemeException::malformed('ht tp')->getMessage());
        self::assertSame(
            'The URL scheme "ftp" is not allowed. Allowed schemes: http, https.',
            InvalidSchemeException::notAllowed('ftp', ['http', 'https'])->getMessage(),
        );
        self::assertStringEndsWith('(none).', InvalidSchemeException::notAllowed('ftp', [])->getMessage());
    }

    public function testMessagesNeutralizeControlCharactersAndTruncate(): void
    {
        $long = str_repeat('a', 300);

        self::assertStringContainsString('\x0D\x0A', InvalidURLException::forInput("a\r\nb", 'x')->getMessage());
        self::assertStringContainsString('...', InvalidURLException::forInput($long, 'x')->getMessage());
        self::assertSame(
            'Unsafe URL "a\x0D\x0Ab": reason.',
            UnsafeURLException::because("a\r\nb", 'reason')->getMessage(),
        );
        self::assertSame(
            'Unsafe URL "a\xC2\x85b\xE2\x80\xA8c": reason.',
            UnsafeURLException::because("a\u{85}b\u{2028}c", 'reason')->getMessage(),
            'C1 controls and line separators too.',
        );
        self::assertStringContainsString(
            str_repeat('a', 200) . '...',
            UnsafeURLException::because($long, 'r')->getMessage(),
        );
        self::assertSame([], UnsafeURLException::because('x', 'y')->violations());
    }

    public function testCredentialsAreMaskedEvenWhenTheUrlCannotBeParsed(): void
    {
        // Security review: tokens used as usernames, and passwords in malformed URLs, leaked into messages.
        $urls = [
            'https://ghp_SECRETTOKEN123@github.com/ x',
            'https://alice:hunter2@example.com:99999/',
            '//user:pw@host/',
        ];
        foreach ($urls as $url) {
            $message = InvalidURLException::forInput($url, 'x')->getMessage()
                . UnsafeURLException::because($url, 'x')->getMessage();

            foreach (['SECRETTOKEN', 'hunter2', 'alice', 'user:pw'] as $secret) {
                self::assertStringNotContainsString($secret, $message, $url);
            }
            self::assertStringContainsString('***@', $message);
        }
    }

    public function testUsernamesAreNotEchoedByComponentErrors(): void
    {
        try {
            new URLComponents(path: '/x', user: 'ghp_SECRETTOKEN');
            self::fail('Expected InvalidURLException.');
        } catch (InvalidURLException $e) {
            self::assertStringNotContainsString('SECRETTOKEN', $e->getMessage());
        }
    }

    public function testFromResultCarriesViolationsAndMasksPasswords(): void
    {
        $url = 'https://admin:hunter2@10.0.0.1/';
        $result = new SecurityResult(
            $url,
            URLComponents::fromString($url),
            [Violation::Credentials, Violation::PrivateNetwork],
        );

        $exception = UnsafeURLException::fromResult($result);

        self::assertSame([Violation::Credentials, Violation::PrivateNetwork], $exception->violations());
        self::assertStringNotContainsString('hunter2', $exception->getMessage());
        self::assertStringNotContainsString('admin', $exception->getMessage());
        self::assertStringContainsString('https://***@10.0.0.1/', $exception->getMessage());
        self::assertStringContainsString(
            Violation::Credentials->message() . '; ' . Violation::PrivateNetwork->message(),
            $exception->getMessage(),
        );
    }
}
