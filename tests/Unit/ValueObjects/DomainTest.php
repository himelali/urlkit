<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    public function testHostname(): void
    {
        $domain = Domain::fromString('Shop.Example.CO.UK');

        self::assertTrue($domain->isHostname());
        self::assertFalse($domain->isIP());
        self::assertSame('Shop.Example.CO.UK', $domain->value());
        self::assertSame('shop.example.co.uk', $domain->normalized());
        self::assertSame(['shop', 'example', 'co', 'uk'], $domain->labels());
        self::assertSame('uk', $domain->tld());
        self::assertNull($domain->ip());
    }

    public function testIPv4(): void
    {
        $domain = Domain::fromString('192.168.1.10');

        self::assertTrue($domain->isIPv4());
        self::assertTrue($domain->isIP());
        self::assertFalse($domain->isIPv6());
        self::assertSame('192.168.1.10', $domain->ip());
        self::assertSame([], $domain->labels());
        self::assertNull($domain->tld());
    }

    public function testIPv6WithAndWithoutBrackets(): void
    {
        $bracketed = Domain::fromString('[2001:DB8:0:0::1]');
        $bare = Domain::fromString('2001:db8::1');

        self::assertTrue($bracketed->isIPv6());
        self::assertSame('[2001:DB8:0:0::1]', $bracketed->value());
        self::assertSame('2001:DB8:0:0::1', $bracketed->ip());
        self::assertSame('[2001:db8::1]', $bracketed->normalized());
        self::assertSame('[2001:db8::1]', $bare->value());
        self::assertTrue($bracketed->equals($bare));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHosts(): iterable
    {
        yield 'empty' => [''];
        yield 'only a dot' => ['.'];
        yield 'empty label' => ['a..b'];
        yield 'leading hyphen' => ['-a.com'];
        yield 'trailing hyphen' => ['a-.com'];
        yield 'space' => ['a b.com'];
        yield 'label too long' => [str_repeat('a', 64) . '.com'];
        yield 'name too long' => [implode('.', array_fill(0, 5, str_repeat('a', 63)))];
        yield 'invalid characters' => ['exa!mple.com'];
        yield 'invalid bracketed ip' => ['[not-an-ip]'];
        yield 'bracketed ipv4' => ['[127.0.0.1]'];
        yield 'percent' => ['ex%41mple.com'];
        yield 'invalid utf-8' => ["\xC3\x28.com"];
    }

    #[DataProvider('invalidHosts')]
    public function testRejectsInvalidHosts(string $host): void
    {
        self::assertNull(Domain::tryFrom($host));

        $this->expectException(InvalidURLException::class);
        Domain::fromString($host);
    }

    public function testAcceptsUnderscoresAndTrailingDot(): void
    {
        self::assertTrue(Domain::fromString('_dmarc.example.com')->isHostname());
        self::assertSame('example.com', Domain::fromString('Example.com.')->normalized());
        self::assertSame(str_repeat('a', 63) . '.com', Domain::fromString(str_repeat('a', 63) . '.com')->value());
    }

    #[RequiresPhpExtension('intl')]
    public function testInternationalizedDomainNames(): void
    {
        $unicode = Domain::fromString('Bücher.de');
        $ascii = Domain::fromString('xn--bcher-kva.de');

        self::assertSame('xn--bcher-kva.de', $unicode->toAscii());
        self::assertSame('xn--bcher-kva.de', $unicode->normalized());
        self::assertSame('bücher.de', $ascii->toUnicode());
        self::assertSame('example.com', Domain::fromString('example.com')->toUnicode());
        self::assertTrue($unicode->equals($ascii));
        self::assertSame('xn--bcher-kva.de.', Domain::fromString('bücher.de.')->toAscii());
    }

    #[RequiresPhpExtension('intl')]
    public function testRejectsInvalidInternationalizedNames(): void
    {
        self::assertNull(
            Domain::tryFrom("a\u{200D}b.com"),
            'Zero-width joiner outside a valid context is rejected (CONTEXTJ).',
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function numericHosts(): iterable
    {
        yield 'decimal integer' => ['2130706433', true];
        yield 'hex' => ['0x7f000001', true];
        yield 'short form' => ['127.1', true];
        yield 'mixed hex' => ['0x7f.0.0.1', true];
        yield 'octal' => ['0177.0.0.1', true];
        yield 'regular hostname' => ['example.com', false];
        yield 'digits in label' => ['123abc.com', false];
        yield 'dotted ipv4 is an ip, not a numeric name' => ['127.0.0.1', false];
    }

    #[DataProvider('numericHosts')]
    public function testDetectsHostsThatResolveAsIPv4InBrowsers(string $host, bool $numeric): void
    {
        self::assertSame($numeric, Domain::fromString($host)->isNumeric());
    }

    public function testLocalhost(): void
    {
        self::assertTrue(Domain::fromString('LOCALHOST')->isLocalhost());
        self::assertTrue(Domain::fromString('app.localhost')->isLocalhost());
        self::assertTrue(Domain::fromString('localhost.')->isLocalhost());
        self::assertFalse(Domain::fromString('localhost.example.com')->isLocalhost());
        self::assertFalse(Domain::fromString('127.0.0.1')->isLocalhost());
    }

    public function testSubdomainOf(): void
    {
        $domain = Domain::fromString('api.Example.com');

        self::assertTrue($domain->isSubdomainOf('example.com'));
        self::assertTrue($domain->isSubdomainOf(Domain::fromString('EXAMPLE.COM.')));
        self::assertFalse($domain->isSubdomainOf('api.example.com'));
        self::assertFalse(Domain::fromString('evilexample.com')->isSubdomainOf('example.com'));
        self::assertFalse(Domain::fromString('127.0.0.1')->isSubdomainOf('0.0.1'));
    }

    public function testEquals(): void
    {
        self::assertTrue(Domain::fromString('Example.COM')->equals('example.com.'));
        self::assertFalse(Domain::fromString('example.com')->equals('example.org'));
        self::assertFalse(Domain::fromString('example.com')->equals('not valid'));
    }

    public function testSerialization(): void
    {
        $domain = Domain::fromString('Example.com');

        self::assertSame('Example.com', (string) $domain);
        self::assertSame('Example.com', $domain->toString());
        self::assertSame('"Example.com"', json_encode($domain));
    }
}
