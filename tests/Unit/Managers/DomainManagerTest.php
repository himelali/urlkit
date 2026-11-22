<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\DomainManager;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class DomainManagerTest extends TestCase
{
    private DomainManager $domains;

    protected function setUp(): void
    {
        $this->domains = new DomainManager();
    }

    /**
     * [input, hostname, registrable domain, subdomain, public suffix, tld]
     *
     * @return iterable<string, array{string, ?string, ?string, ?string, ?string, ?string}>
     */
    public static function hosts(): iterable
    {
        yield 'simple' => ['https://www.example.com/', 'www.example.com', 'example.com', 'www', 'com', 'com'];
        yield 'multi-label suffix' => [
            'https://Shop.EU.Example.CO.UK/x',
            'shop.eu.example.co.uk',
            'example.co.uk',
            'shop.eu',
            'co.uk',
            'uk',
        ];
        yield 'bare host' => ['blog.example.org', 'blog.example.org', 'example.org', 'blog', 'org', 'org'];
        yield 'protocol relative' => [
            '//cdn.example.net/app.js',
            'cdn.example.net',
            'example.net',
            'cdn',
            'net',
            'net',
        ];
        yield 'private section' => [
            'https://user.github.io/',
            'user.github.io',
            'user.github.io',
            null,
            'github.io',
            'io',
        ];
        yield 'public suffix itself' => ['https://co.uk/', 'co.uk', null, null, 'co.uk', 'uk'];
        yield 'wildcard rule' => ['https://a.b.example.ck/', 'a.b.example.ck', 'b.example.ck', 'a', 'example.ck', 'ck'];
        yield 'exception rule' => ['https://www.ck/', 'www.ck', 'www.ck', null, 'ck', 'ck'];
        yield 'unlisted tld' => [
            'http://app.internal-test/',
            'app.internal-test',
            'app.internal-test',
            null,
            'internal-test',
            'internal-test',
        ];
        yield 'single label' => ['http://localhost/', 'localhost', null, null, 'localhost', 'localhost'];
        yield 'trailing dot' => ['https://example.com./', 'example.com', 'example.com', null, 'com', 'com'];
        yield 'ipv4' => ['http://192.168.0.1/', '192.168.0.1', null, null, null, null];
        yield 'ipv6' => ['http://[2001:DB8::1]/', '2001:db8::1', null, null, null, null];
        yield 'numeric alias' => ['http://2130706433/', '2130706433', null, null, null, null];
        yield 'no host' => ['/relative/path', null, null, null, null, null];
        yield 'invalid' => ['https://exa mple.com', null, null, null, null, null];
    }

    #[DataProvider('hosts')]
    public function testExtraction(
        string $input,
        ?string $hostname,
        ?string $domain,
        ?string $subdomain,
        ?string $suffix,
        ?string $tld,
    ): void {
        $d = $this->domains;

        self::assertSame($hostname, $d->extractHostname($input), 'hostname');
        self::assertSame($domain, $d->extractDomain($input), 'domain');
        self::assertSame($domain, $d->extractRootDomain($input), 'root domain');
        self::assertSame($subdomain, $d->extractSubdomain($input), 'subdomain');
        self::assertSame($suffix, $d->extractPublicSuffix($input), 'public suffix');
        self::assertSame($tld, $d->extractTLD($input), 'tld');
    }

    public function testPrivateRulesCanBeExcluded(): void
    {
        self::assertSame('github.io', $this->domains->extractDomain('https://user.github.io/', includePrivate: false));
        self::assertSame('user', $this->domains->extractSubdomain('https://user.github.io/', includePrivate: false));
        self::assertSame('io', $this->domains->extractPublicSuffix('https://user.github.io/', includePrivate: false));
    }

    #[RequiresPhpExtension('intl')]
    public function testInternationalizedDomains(): void
    {
        $d = $this->domains;

        self::assertSame('xn--bcher-kva.de', $d->extractHostname('https://Bücher.de/'));
        self::assertSame(
            'xn--55qx5d.cn',
            $d->extractPublicSuffix('https://例子.公司.cn/'),
            'Unicode PSL rules are compiled to punycode.',
        );
        self::assertSame('xn--fsqu00a.xn--55qx5d.cn', $d->extractDomain('https://例子.公司.cn/'));
        self::assertSame('xn--bcher-kva.de', $d->toPunycode('bücher.de'));
        self::assertSame('bücher.de', $d->toUnicode('xn--bcher-kva.de'));
    }

    public function testExtractIPAddress(): void
    {
        $d = $this->domains;

        self::assertSame('127.0.0.1', $d->extractIPAddress('http://127.0.0.1:8080/'));
        self::assertSame('127.0.0.1', $d->extractIPAddress('http://2130706433/'), 'Decoded the way browsers connect.');
        self::assertSame('2001:db8::1', $d->extractIPAddress('[2001:DB8:0::1]'));
        self::assertNull($d->extractIPAddress('https://example.com'));
    }

    public function testNormalizeDomain(): void
    {
        self::assertSame('example.com', $this->domains->normalizeDomain('Example.COM.'));
        self::assertSame('::1', $this->domains->normalizeDomain('[0:0::1]'));

        $this->expectException(InvalidURLException::class);
        $this->domains->normalizeDomain('not a host');
    }

    public function testCompareDomainAndSameHost(): void
    {
        $d = $this->domains;

        self::assertTrue($d->compareDomain('https://a.example.co.uk', 'b.example.co.uk'));
        self::assertFalse($d->compareDomain('https://a.github.io', 'https://b.github.io'));
        self::assertTrue($d->compareDomain('http://127.0.0.1', '127.0.0.1'));
        self::assertTrue($d->compareDomain('http://localhost:3000', 'http://LOCALHOST'));
        self::assertFalse($d->compareDomain('/relative', '/relative'));
        self::assertTrue($d->isSameHost('https://Example.com', 'example.com.'));
        self::assertFalse($d->isSameHost('https://a.example.com', 'example.com'));
    }

    public function testSubdomainAndPublicSuffixChecks(): void
    {
        $d = $this->domains;

        self::assertTrue($d->isSubdomainOf('https://api.example.com', 'example.com'));
        self::assertFalse($d->isSubdomainOf('https://evilexample.com', 'example.com'));
        self::assertFalse($d->isSubdomainOf('https://example.com', 'not a host'));
        self::assertTrue($d->isPublicSuffix('co.uk'));
        self::assertTrue($d->isPublicSuffix('github.io'));
        self::assertFalse($d->isPublicSuffix('github.io', includePrivate: false));
        self::assertFalse($d->isPublicSuffix('example.co.uk'));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function ipClasses(): iterable
    {
        // [input, private, public]
        yield 'rfc1918' => ['http://10.1.2.3/', true, false];
        yield 'rfc1918 172' => ['172.20.0.1', true, false];
        yield 'cgnat' => ['100.64.1.1', true, false];
        yield 'ula' => ['http://[fd00::1]/', true, false];
        yield 'public v4' => ['http://8.8.8.8/', false, true];
        yield 'public v6' => ['2606:4700:4700::1111', false, true];
        yield 'loopback is neither' => ['127.0.0.1', false, false];
        yield 'hostname is neither' => ['https://example.com', false, false];
        yield 'mapped private' => ['[::ffff:192.168.1.1]', true, false];
    }

    #[DataProvider('ipClasses')]
    public function testIPClassification(string $input, bool $private, bool $public): void
    {
        self::assertSame($private, $this->domains->isPrivateIPAddress($input));
        self::assertSame($public, $this->domains->isPublicIPAddress($input));
    }

    public function testDomainOf(): void
    {
        self::assertSame(
            'example.com',
            $this->domains->domainOf(URLComponents::fromString('https://example.com'))?->value(),
        );
        self::assertNull($this->domains->domainOf('https://'));
        self::assertNull($this->domains->domainOf('example.com:8080'));
    }
}
