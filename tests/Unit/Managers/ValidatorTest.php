<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Managers\Validator;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        $this->validator = new Validator();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function validity(): iterable
    {
        yield 'https' => ['https://example.com/path?q=1#f', true];
        yield 'ip host' => ['http://127.0.0.1:8080/', true];
        yield 'ipv6 host' => ['http://[::1]/', true];
        yield 'mailto' => ['mailto:john@example.com', true];
        yield 'custom scheme' => ['myapp://open/item', true];
        yield 'javascript is syntactically valid' => ['javascript:alert(1)', true];
        yield 'relative path' => ['/path', false];
        yield 'bare word' => ['hello', false];
        yield 'schemeless host' => ['example.com', false];
        yield 'protocol relative' => ['//example.com', false];
        yield 'space' => ['https://exa mple.com', false];
        yield 'http without host' => ['http:///path', false];
        yield 'empty label' => ['https://a..b.com/', false];
        yield 'reg-name sub-delims are not a web hostname' => ['https://exa!mple.com/', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('validity')]
    public function testIsValid(string $url, bool $expected): void
    {
        self::assertSame($expected, $this->validator->isValid($url));
    }

    public function testIsValidWithSchemeAllowlist(): void
    {
        self::assertTrue($this->validator->isValid('HTTPS://example.com', ['http', 'https']));
        self::assertFalse($this->validator->isValid('javascript:alert(1)', ['http', 'https']));
        self::assertFalse($this->validator->isValid('ftp://example.com', ['HTTPS']));
    }

    public function testIsValidReference(): void
    {
        self::assertTrue($this->validator->isValidReference('/path?q'));
        self::assertTrue($this->validator->isValidReference('../a'));
        self::assertTrue($this->validator->isValidReference(''));
        self::assertFalse($this->validator->isValidReference('/a b'));
    }

    public function testAbsoluteAndRelative(): void
    {
        self::assertTrue($this->validator->isAbsolute('https://example.com'));
        self::assertFalse($this->validator->isAbsolute('/a'));
        self::assertTrue($this->validator->isRelative('/a'));
        self::assertTrue($this->validator->isRelative('//example.com'));
        self::assertFalse($this->validator->isRelative('https://example.com'));
        self::assertFalse($this->validator->isRelative('/a b'));
    }

    public function testSchemes(): void
    {
        self::assertTrue($this->validator->isSecure('HTTPS://example.com'));
        self::assertTrue($this->validator->isSecure('wss://example.com'));
        self::assertFalse($this->validator->isSecure('http://example.com'));
        self::assertTrue($this->validator->isHTTP('http://example.com'));
        self::assertFalse($this->validator->isHTTP('https://example.com'));
        self::assertTrue($this->validator->isHTTPS('https://example.com'));
        self::assertFalse($this->validator->isHTTPS('/relative'));
        self::assertFalse($this->validator->isHTTPS('not valid url'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function externalLinks(): iterable
    {
        yield 'same host' => ['https://example.com/other', false];
        yield 'same host different case and scheme' => ['http://EXAMPLE.com/', false];
        yield 'relative path' => ['/about', false];
        yield 'query only' => ['?page=2', false];
        yield 'subdomain' => ['https://blog.example.com/', true];
        yield 'other domain' => ['https://evil.com/', true];
        yield 'protocol relative other domain' => ['//evil.com/x', true];
        yield 'empty authority (browsers go to evil.com)' => ['///evil.com', true];
        yield 'userinfo trick' => ['https://example.com@evil.com/', true];
    }

    #[DataProvider('externalLinks')]
    public function testIsExternalAndInternal(string $url, bool $external): void
    {
        self::assertSame($external, $this->validator->isExternal($url, 'https://example.com/page'));
        self::assertSame(!$external, $this->validator->isInternal($url, 'https://example.com/page'));
    }

    public function testExternalWithInvalidInput(): void
    {
        self::assertFalse($this->validator->isExternal('https://a b', 'https://example.com'));
        self::assertFalse($this->validator->isInternal('https://a b', 'https://example.com'));
    }

    public function testSameHostDomainAndOrigin(): void
    {
        $v = $this->validator;

        self::assertTrue($v->isSameHost('https://Example.com/a', 'http://example.com./b'));
        self::assertFalse($v->isSameHost('https://a.example.com', 'https://example.com'));

        self::assertTrue($v->isSameDomain('https://a.example.co.uk', 'https://b.example.co.uk'));
        self::assertFalse($v->isSameDomain('https://a.github.io', 'https://b.github.io'));
        self::assertFalse($v->isSameDomain('https://example.com', 'https://example.org'));

        self::assertTrue($v->isSameOrigin('https://example.com/a', 'https://EXAMPLE.com:443/b?x'));
        self::assertFalse($v->isSameOrigin('https://example.com', 'http://example.com'));
        self::assertFalse($v->isSameOrigin('/relative', '/relative'));
    }

    public function testHasPredicates(): void
    {
        $v = $this->validator;
        $url = 'https://u:p@example.com:8080/file.PDF?a=1&f[x]=2#top';

        self::assertTrue($v->hasQuery($url));
        self::assertTrue($v->hasQuery($url, 'f'));
        self::assertFalse($v->hasQuery($url, 'b'));
        self::assertTrue($v->hasQuery('https://example.com/?'));
        self::assertFalse($v->hasQuery('https://example.com/'));
        self::assertTrue($v->hasFragment($url));
        self::assertTrue($v->hasPort($url));
        self::assertTrue($v->hasPort('https://example.com:443'));
        self::assertFalse($v->hasPort('https://example.com'));
        self::assertTrue($v->hasCredentials($url));
        self::assertFalse($v->hasCredentials('https://example.com'));
        self::assertTrue($v->hasExtension($url));
        self::assertTrue($v->hasExtension($url, 'pdf'));
        self::assertTrue($v->hasExtension($url, ['.jpg', '.Pdf']));
        self::assertFalse($v->hasExtension($url, 'jpg'));
        self::assertFalse($v->hasExtension('https://example.com/dir/'));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function localHosts(): iterable
    {
        // [input, isLocal, isLoopback]
        yield 'localhost url' => ['http://localhost:3000/', true, true];
        yield 'localhost bare' => ['LOCALHOST', true, true];
        yield 'localhost subdomain' => ['http://api.localhost/', true, true];
        yield 'loopback v4' => ['http://127.0.0.1/', true, true];
        yield 'loopback v4 range' => ['127.10.20.30', true, true];
        yield 'loopback v6' => ['http://[::1]/', true, true];
        yield 'mapped loopback' => ['http://[::ffff:127.0.0.1]/', true, true];
        yield 'numeric loopback alias' => ['http://2130706433/', true, true];
        yield 'hex loopback alias' => ['http://0x7f.1/', true, true];
        yield 'unspecified v4' => ['http://0.0.0.0/', true, false];
        yield 'unspecified v6' => ['[::]', true, false];
        yield 'private ip' => ['http://192.168.1.1/', false, false];
        yield 'public host' => ['https://example.com/', false, false];
        yield 'localhost lookalike' => ['https://localhost.evil.com/', false, false];
        yield 'invalid' => ['not a host', false, false];
    }

    #[DataProvider('localHosts')]
    public function testIsLocalAndIsLoopback(string $input, bool $local, bool $loopback): void
    {
        self::assertSame($local, $this->validator->isLocal($input));
        self::assertSame($loopback, $this->validator->isLoopback($input));
    }

    public function testIPVersions(): void
    {
        $v = $this->validator;

        self::assertTrue($v->isIPv4('http://10.0.0.1/'));
        self::assertTrue($v->isIPv4('10.0.0.1'));
        self::assertFalse($v->isIPv4('http://2130706433/'));
        self::assertFalse($v->isIPv4('https://example.com'));
        self::assertTrue($v->isIPv6('http://[2001:db8::1]/'));
        self::assertTrue($v->isIPv6('2001:db8::1'));
        self::assertFalse($v->isIPv6('10.0.0.1'));
    }

    public function testAcceptsComponents(): void
    {
        self::assertTrue($this->validator->isValid(URLComponents::fromString('https://example.com')));
    }
}
