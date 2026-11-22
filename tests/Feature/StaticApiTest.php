<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\UnsafeURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class StaticApiTest extends TestCase
{
    private const URL = 'https://john:secret@Shop.Example.co.uk:8443/catalog/my%20item.PDF'
        . '?page=2&tags[]=a&utm_source=x#reviews';

    protected function setUp(): void
    {
        UrlKit::setResolver(new NativeURLResolver([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/app/products/list?page=2',
            'SCRIPT_NAME' => '/app/index.php',
            'HTTP_REFERER' => 'https://example.com/app/home',
        ]));
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    // ---------------------------------------------------------------- examples from the brief

    public function testBriefExamples(): void
    {
        self::assertSame(
            'https://example.com/products?id=10',
            UrlKit::normalize('HTTPS://Example.COM:443/products?id=10'),
        );
        self::assertSame('example.com', UrlKit::host('https://example.com/products'));
        self::assertSame('2', UrlKit::getQuery('https://example.com/products?page=2', 'page'));
        self::assertSame(
            'https://example.com/products?page=2&sort=latest',
            UrlKit::addQuery('https://example.com/products', ['page' => 2, 'sort' => 'latest']),
        );
    }

    // ---------------------------------------------------------------- A. information

    public function testRequestInformation(): void
    {
        self::assertSame('https://example.com/app/products/list', UrlKit::current());
        self::assertSame('https://example.com/app/products/list?page=2', UrlKit::full());
        self::assertSame('https://example.com/app/home', UrlKit::previous());
        self::assertSame('https://example.com/app', UrlKit::root());
        self::assertSame('https://example.com/app/', UrlKit::home());
        self::assertSame('https://example.com', UrlKit::base());
        self::assertSame('https://example.com', UrlKit::origin());
    }

    public function testRequestInformationWithoutRequest(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        self::assertNull(UrlKit::current());
        self::assertNull(UrlKit::full());
        self::assertNull(UrlKit::root());
        self::assertNull(UrlKit::home());
        self::assertNull(UrlKit::base());
        self::assertNull(UrlKit::origin());
        self::assertSame('/fallback', UrlKit::previous('/fallback'));
    }

    public function testComponentInformation(): void
    {
        self::assertSame('https', UrlKit::scheme(self::URL));
        self::assertSame('Shop.Example.co.uk', UrlKit::host(self::URL));
        self::assertSame('shop.example.co.uk', UrlKit::hostname(self::URL));
        self::assertSame('example.co.uk', UrlKit::domain(self::URL));
        self::assertSame(8443, UrlKit::port(self::URL));
        self::assertNull(UrlKit::port('https://example.com'));
        self::assertSame(443, UrlKit::port('https://example.com', effective: true));
        self::assertSame('/catalog/my%20item.PDF', UrlKit::path(self::URL));
        self::assertSame('page=2&tags[]=a&utm_source=x', UrlKit::query(self::URL));
        self::assertNull(UrlKit::query('https://example.com'));
        self::assertSame('reviews', UrlKit::fragment(self::URL));
        self::assertSame('john', UrlKit::username(self::URL));
        self::assertSame('secret', UrlKit::password(self::URL));
        self::assertSame('john:secret@Shop.Example.co.uk:8443', UrlKit::authority(self::URL));
        self::assertSame('https://john:secret@Shop.Example.co.uk:8443', UrlKit::base(self::URL));
        self::assertSame('https://shop.example.co.uk:8443', UrlKit::origin(self::URL));
        self::assertNull(UrlKit::base('/relative'));
        self::assertNull(UrlKit::origin('mailto:a@example.com'));
    }

    public function testPathInformation(): void
    {
        self::assertSame(['catalog', 'my item.PDF'], UrlKit::segments(self::URL));
        self::assertSame(['catalog', 'my item.PDF'], UrlKit::pathSegments(self::URL));
        self::assertSame('catalog', UrlKit::segment(self::URL, 1));
        self::assertSame('my item.PDF', UrlKit::segment(self::URL, -1));
        self::assertSame('none', UrlKit::segment(self::URL, 5, 'none'));
        self::assertSame('catalog', UrlKit::firstSegment(self::URL));
        self::assertSame('my item.PDF', UrlKit::lastSegment(self::URL));
        self::assertSame('my item.PDF', UrlKit::filename(self::URL));
        self::assertSame('PDF', UrlKit::extension(self::URL));
        self::assertSame('/catalog', UrlKit::directory(self::URL));
    }

    public function testParse(): void
    {
        self::assertInstanceOf(URLComponents::class, UrlKit::parse(self::URL));
        self::assertNull(UrlKit::parse('https://exa mple.com'));
        self::assertSame('/a', UrlKit::parseOrFail('/a')->path());

        $this->expectException(InvalidURLException::class);
        UrlKit::parseOrFail('https://exa mple.com');
    }

    public function testInspectMasksThePassword(): void
    {
        $info = UrlKit::inspect(self::URL);

        self::assertSame(
            'https://john:********@Shop.Example.co.uk:8443/catalog/my%20item.PDF?page=2&tags[]=a&utm_source=x#reviews',
            $info['url'],
        );
        self::assertSame('********', $info['password']);
        self::assertSame('john:********@Shop.Example.co.uk:8443', $info['authority']);
        self::assertStringNotContainsString('secret', (string) json_encode($info));
        self::assertSame('shop.example.co.uk', $info['hostname']);
        self::assertSame('example.co.uk', $info['domain']);
        self::assertSame('shop', $info['subdomain']);
        self::assertSame('co.uk', $info['public_suffix']);
        self::assertSame('uk', $info['tld']);
        self::assertNull($info['ip']);
        self::assertSame(8443, $info['effective_port']);
        self::assertSame('https://shop.example.co.uk:8443', $info['origin']);
        self::assertSame(['catalog', 'my item.PDF'], $info['segments']);
        self::assertSame(['page' => '2', 'tags' => ['a'], 'utm_source' => 'x'], $info['query_parameters']);
    }

    public function testInspectWithoutCredentials(): void
    {
        $info = UrlKit::inspect('http://127.0.0.1/');

        self::assertNull($info['password']);
        self::assertSame('127.0.0.1', $info['ip']);
        self::assertSame('http://127.0.0.1/', $info['url']);
    }

    public function testMetadata(): void
    {
        $meta = UrlKit::metadata(self::URL);

        self::assertTrue($meta['valid']);
        self::assertTrue($meta['absolute']);
        self::assertFalse($meta['relative']);
        self::assertSame('https', $meta['scheme']);
        self::assertTrue($meta['secure']);
        self::assertTrue($meta['has_credentials']);
        self::assertTrue($meta['has_port']);
        self::assertTrue($meta['has_query']);
        self::assertTrue($meta['has_fragment']);
        self::assertFalse($meta['is_ip']);
        self::assertSame(2, $meta['depth']);
        self::assertSame(3, $meta['query_count']);
        self::assertSame(strlen(self::URL), $meta['length']);

        $local = UrlKit::metadata('//[::1]/x');
        self::assertTrue($local['protocol_relative']);
        self::assertTrue($local['is_ipv6']);
        self::assertTrue($local['is_local']);
        self::assertFalse($local['valid']);
        self::assertNull($local['scheme']);
    }

    // ---------------------------------------------------------------- B. creation

    public function testTo(): void
    {
        self::assertSame('https://example.com/app', UrlKit::to());
        self::assertSame('https://example.com/app/', UrlKit::to('/'));
        self::assertSame('https://example.com/app/products', UrlKit::to('/products'));
        self::assertSame(
            'https://example.com/app/products?sort=a&page=2#top',
            UrlKit::to('products?sort=a#top', ['page' => 2]),
        );
        self::assertSame('http://example.com/app/x', UrlKit::to('x', secure: false));
        self::assertSame('https://cdn.example.com/x', UrlKit::to('//cdn.example.com/x'));
        self::assertSame('https://other.com/?a=1', UrlKit::to('https://other.com/', ['a' => 1]));
    }

    public function testToRequiresRoot(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        $this->expectException(URLException::class);
        UrlKit::to('/x');
    }

    public function testBuildJoinConcatAppendPrepend(): void
    {
        self::assertSame(
            'https://example.com/a%20b?x=1',
            UrlKit::build(['scheme' => 'https', 'host' => 'example.com', 'path' => '/a b', 'query' => ['x' => 1]]),
        );
        self::assertSame('https://example.com/api/users/42', UrlKit::join('https://example.com/api', 'users', 42));
        self::assertSame('https://example.com/api/v1', UrlKit::concat('https://example.com/', '/api/', 'v1'));
        self::assertSame('https://example.com/a/b/c', UrlKit::append('https://example.com/a', 'b', 'c'));
        self::assertSame('https://example.com/v1/users', UrlKit::prepend('https://example.com/users', 'v1'));
    }

    public function testWithers(): void
    {
        $url = 'https://user:pw@example.com:8080/a?x=1#f';

        self::assertSame('http://user:pw@example.com:8080/a?x=1#f', UrlKit::withScheme($url, 'http'));
        self::assertSame('https://user:pw@shop.example.com:8080/a?x=1#f', UrlKit::withHost($url, 'shop.example.com'));
        self::assertSame('https://user:pw@example.com/a?x=1#f', UrlKit::withPort($url, null));
        self::assertSame('https://user:pw@example.com:8080/my%20docs?x=1#f', UrlKit::withPath($url, 'my docs'));
        self::assertSame('https://user:pw@example.com:8080/a?page=2#f', UrlKit::withQuery($url, ['page' => 2]));
        self::assertSame('https://user:pw@example.com:8080/a?q=a%20b#f', UrlKit::withQuery($url, '?q=a b'));
        self::assertSame('https://user:pw@example.com:8080/a#f', UrlKit::withQuery($url, null));
        self::assertSame(
            'https://user:pw@example.com:8080/a?x=1#section%202',
            UrlKit::withFragment($url, '#section 2'),
        );
        self::assertSame('https://user:pw@example.com:8080/a#f', UrlKit::withoutQuery($url));
        self::assertSame('https://user:pw@example.com:8080/a?x=1', UrlKit::withoutFragment($url));
        self::assertSame('https://example.com:8080/a?x=1#f', UrlKit::withoutCredentials($url));
    }

    public function testResolveAbsoluteRelative(): void
    {
        self::assertSame('https://example.com/docs/b', UrlKit::resolve('https://example.com/docs/a', 'b'));
        self::assertSame('https://example.com/app/b', UrlKit::absolute('b'));
        self::assertSame(
            'https://example.com/b',
            UrlKit::absolute('/b'),
            'absolute() resolves like a browser, unlike to().',
        );
        self::assertSame('https://other.com/x/z', UrlKit::absolute('z', 'https://other.com/x/y'));
        self::assertSame('detail?id=1', UrlKit::relative('https://example.com/app/products/detail?id=1'));
        self::assertSame('../c', UrlKit::relative('https://example.com/a/c', 'https://example.com/a/b/x'));
    }

    public function testRelativeRequiresCurrentUrl(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        $this->expectException(URLException::class);
        UrlKit::relative('https://example.com/a');
    }

    // ---------------------------------------------------------------- C. validation

    public function testValidation(): void
    {
        self::assertTrue(UrlKit::isValid('https://example.com'));
        self::assertFalse(UrlKit::isValid('example.com'));
        self::assertFalse(UrlKit::isValid('javascript:alert(1)', ['http', 'https']));
        self::assertTrue(UrlKit::isValidReference('/a?b'));
        self::assertTrue(UrlKit::isAbsolute('https://example.com'));
        self::assertTrue(UrlKit::isRelative('/a'));
        self::assertTrue(UrlKit::isSecure('wss://example.com'));
        self::assertTrue(UrlKit::isHTTP('http://example.com'));
        self::assertTrue(UrlKit::isHTTPS('https://example.com'));
        self::assertTrue(UrlKit::isSameHost('https://Example.com', 'http://example.com'));
        self::assertTrue(UrlKit::isSameDomain('https://a.example.com', 'https://b.example.com'));
        self::assertTrue(UrlKit::isSameOrigin('https://example.com', 'https://example.com:443/x'));
        self::assertTrue(UrlKit::hasQuery(self::URL));
        self::assertTrue(UrlKit::hasQuery(self::URL, 'tags'));
        self::assertTrue(UrlKit::hasFragment(self::URL));
        self::assertTrue(UrlKit::hasPort(self::URL));
        self::assertTrue(UrlKit::hasCredentials(self::URL));
        self::assertTrue(UrlKit::hasExtension(self::URL, 'pdf'));
        self::assertTrue(UrlKit::isLocal('http://localhost:3000'));
        self::assertTrue(UrlKit::isIPv4('http://10.0.0.1'));
        self::assertTrue(UrlKit::isIPv6('http://[::1]'));
        self::assertTrue(UrlKit::isLoopback('http://2130706433/'));
    }

    public function testPredicatesNeverThrow(): void
    {
        $bad = "https://exa mple.com/\r\n";

        self::assertFalse(UrlKit::isValid($bad));
        self::assertFalse(UrlKit::isAbsolute($bad));
        self::assertFalse(UrlKit::hasQuery($bad));
        self::assertFalse(UrlKit::isLocal($bad));
        self::assertFalse(UrlKit::isSameOrigin($bad, $bad));
        self::assertFalse(UrlKit::isExternal($bad));
        self::assertFalse(UrlKit::isCanonical($bad));
        self::assertFalse(UrlKit::isNormalized($bad));
    }

    public function testExternalAndInternalDefaultToTheApplicationRoot(): void
    {
        self::assertFalse(UrlKit::isExternal('/about'));
        self::assertTrue(UrlKit::isExternal('https://evil.com'));
        self::assertTrue(UrlKit::isExternal('///evil.com'));
        self::assertTrue(UrlKit::isInternal('https://example.com/x'));
        self::assertTrue(UrlKit::isExternal('https://example.com/x', 'https://other.com'));
        self::assertFalse(UrlKit::isInternal('https://example.com/x', 'https://other.com'));
    }

    public function testExternalRequiresBaseWhenNoRoot(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        $this->expectException(URLException::class);
        UrlKit::isExternal('https://evil.com');
    }

    // ---------------------------------------------------------------- D. query

    public function testQueryManagement(): void
    {
        $url = 'https://example.com/p?page=1&sort=latest&tags[]=a';

        self::assertSame(['page' => '1', 'sort' => 'latest', 'tags' => ['a']], UrlKit::getQueries($url));
        self::assertSame('a', UrlKit::getQuery($url, 'tags[0]'));
        self::assertSame('https://example.com/p?page=1&sort=latest&tags[]=a&page=2', UrlKit::addQuery($url, 'page', 2));
        self::assertSame('https://example.com/p?page=2&sort=latest&tags[]=a', UrlKit::setQuery($url, 'page', 2));
        self::assertSame(
            'https://example.com/p?page=3&sort=latest&tags[]=a',
            UrlKit::updateQuery($url, ['page' => 3, 'nope' => 1]),
        );
        self::assertSame(
            ['page' => '1', 'sort' => 'latest', 'tags' => ['a', 'b']],
            UrlKit::getQueries(UrlKit::mergeQuery($url, ['tags' => [1 => 'b']])),
        );
        self::assertSame('https://example.com/p?q=x', UrlKit::replaceQuery($url, ['q' => 'x']));
        self::assertSame('https://example.com/p?page=1', UrlKit::removeQuery($url, ['sort', 'tags']));
        self::assertSame('https://example.com/p', UrlKit::clearQuery($url));
        self::assertTrue(UrlKit::hasQueryKey($url, 'sort'));
        self::assertFalse(UrlKit::hasQueryKey($url, 'x'));
        self::assertSame(3, UrlKit::queryCount($url));
        self::assertSame(['page', 'sort', 'tags'], UrlKit::queryKeys($url));
        self::assertSame(['1', 'latest', ['a']], UrlKit::queryValues($url));
        self::assertSame('page=1&sort=latest&tags[]=a', UrlKit::queryString($url));
        self::assertSame('https://example.com/p?sort=latest', UrlKit::onlyQuery($url, ['sort']));
        self::assertSame('https://example.com/p?tags[]=a', UrlKit::exceptQuery($url, ['page', 'sort']));
        self::assertSame(
            'https://example.com/p?page=1',
            UrlKit::filterQuery($url, static fn (mixed $v, string $k): bool => $k === 'page'),
        );
        self::assertSame(
            'https://example.com/p?page=1&sort=latest&tags[]=a',
            UrlKit::sortQuery('https://example.com/p?tags[]=a&sort=latest&page=1'),
        );
        self::assertSame('https://example.com/p?p=1&sort=latest&tags[]=a', UrlKit::renameQuery($url, 'page', 'p'));
        self::assertSame('https://example.com/p?page=1&tags[]=a', UrlKit::toggleQuery($url, 'sort'));
    }

    // ---------------------------------------------------------------- E. path

    public function testPathManagement(): void
    {
        $url = 'https://example.com/api/v1/users/';

        self::assertSame('https://example.com/api/v1/users/42', UrlKit::appendPath($url, '42'));
        self::assertSame('https://example.com/api/v1/users/42', UrlKit::addPath($url, '42'));
        self::assertSame('https://example.com/en/api/v1/users/', UrlKit::prependPath($url, 'en'));
        self::assertSame('https://example.com/api/users/', UrlKit::removePath($url, 'v1'));
        self::assertSame('https://example.com/api/v2/users/', UrlKit::replacePath($url, 'v1', 'v2'));
        self::assertSame('https://example.com/a/c', UrlKit::normalizePath('https://example.com/a/./b/../%63'));
        self::assertSame('https://example.com/a/b', UrlKit::cleanPath('https://example.com//a//b/'));
        self::assertSame('https://example.com/api/v1/users', UrlKit::trimPath($url));
        self::assertSame(3, UrlKit::pathDepth($url));
        self::assertTrue(UrlKit::pathContains($url, 'v1/users'));
        self::assertTrue(UrlKit::pathStartsWith($url, '/api'));
        self::assertTrue(UrlKit::pathEndsWith($url, 'users/'));
        self::assertSame('/a', UrlKit::addLeadingSlash('a'));
        self::assertSame('a', UrlKit::removeLeadingSlash('/a'));
        self::assertSame('https://example.com/a/', UrlKit::addTrailingSlash('https://example.com/a'));
        self::assertSame('https://example.com/a', UrlKit::removeTrailingSlash('https://example.com/a/'));
        self::assertSame('https://example.com/a/c', UrlKit::removeDotSegments('https://example.com/a/b/../c'));
    }

    // ---------------------------------------------------------------- F. encoding

    public function testEncoding(): void
    {
        self::assertSame('a+b%26c', UrlKit::encode('a b&c'));
        self::assertSame('a b&c', UrlKit::decode('a+b%26c'));
        self::assertSame('a%20b%2Bc', UrlKit::rawEncode('a b+c'));
        self::assertSame('a b+c', UrlKit::rawDecode('a%20b+c'));
        self::assertSame('q=a%20b&x=1', UrlKit::encodeQuery('q=a b&x=1'));
        self::assertSame('q=a b', UrlKit::decodeQuery('q=a+b'));
        self::assertSame('a%2Fb', UrlKit::encodeSegment('a/b'));
        self::assertSame('a/b', UrlKit::decodeSegment('a%2Fb'));
        self::assertSame('/my%20file', UrlKit::encodePath('/my file'));
        self::assertSame('/my file/a%2Fb', UrlKit::decodePath('/my%20file/a%2Fb'));
        self::assertSame('section%201', UrlKit::encodeFragment('section 1'));
        self::assertSame('section 1', UrlKit::decodeFragment('section%201'));
    }

    // ---------------------------------------------------------------- G. domains

    public function testDomainManagement(): void
    {
        self::assertSame('example.co.uk', UrlKit::extractDomain(self::URL));
        self::assertSame('example.co.uk', UrlKit::extractRootDomain('shop.example.co.uk'));
        self::assertSame('github.io', UrlKit::extractDomain('a.github.io', includePrivate: false));
        self::assertSame('shop.example.co.uk', UrlKit::extractHostname(self::URL));
        self::assertSame('shop', UrlKit::extractSubdomain(self::URL));
        self::assertSame('co.uk', UrlKit::extractPublicSuffix(self::URL));
        self::assertSame('uk', UrlKit::extractTLD(self::URL));
        self::assertSame('127.0.0.1', UrlKit::extractIPAddress('http://0x7f.1/'));
        self::assertSame('example.com', UrlKit::normalizeDomain('EXAMPLE.com.'));
        self::assertTrue(UrlKit::compareDomain('https://a.example.com', 'b.example.com'));
        self::assertTrue(UrlKit::isPrivateIPAddress('http://192.168.1.1'));
        self::assertTrue(UrlKit::isPublicIPAddress('8.8.8.8'));
    }

    #[RequiresPhpExtension('intl')]
    public function testPunycode(): void
    {
        self::assertSame('xn--bcher-kva.de', UrlKit::toPunycode('bücher.de'));
        self::assertSame('bücher.de', UrlKit::toUnicode('xn--bcher-kva.de'));
    }

    // ---------------------------------------------------------------- H. normalization

    public function testNormalization(): void
    {
        $messy = 'HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&b=2&a=1&e=#frag';

        self::assertSame('https://www.example.com//a/b/?utm_source=x&b=2&a=1&e=#frag', UrlKit::normalize($messy));
        self::assertSame('https://www.example.com/a/b/?b=2&a=1&e=', UrlKit::canonicalize($messy));
        self::assertSame('https://www.example.com/a/b/?a=1&b=2&e=', UrlKit::canonical($messy, sortQuery: true));
        self::assertTrue(UrlKit::isCanonical('https://example.com/a'));
        self::assertFalse(UrlKit::isCanonical($messy));
        self::assertTrue(UrlKit::isNormalized('https://example.com/a'));
        self::assertFalse(UrlKit::isNormalized($messy));
        self::assertSame('HTTPS://www.example.com', UrlKit::lowercaseHost('HTTPS://WWW.Example.COM'));
        self::assertSame('https://WWW.Example.COM', UrlKit::normalizeScheme('HTTPS://WWW.Example.COM'));
        self::assertSame('https://example.com/', UrlKit::removeDefaultPort('https://example.com:443/'));
        self::assertSame('https://example.com/a/b', UrlKit::removeDuplicateSlashes('https://example.com//a//b'));
        self::assertSame('https://example.com/', UrlKit::removeWWW('https://www.example.com/'));
        self::assertSame('https://www.example.com/', UrlKit::addWWW('https://example.com/'));
        self::assertSame('https://example.com/', UrlKit::removeEmptyQuery('https://example.com/?'));
        self::assertSame('https://example.com/?a=1', UrlKit::removeEmptyParameters('https://example.com/?a=1&b='));
        self::assertSame(
            'https://example.com/?id=1',
            UrlKit::removeTrackingParameters('https://example.com/?id=1&gclid=x'),
        );
        self::assertSame(
            'https://example.com/?gclid=x',
            UrlKit::removeTrackingParameters('https://example.com/?id=1&gclid=x', ['id']),
        );
        self::assertSame('https://example.com/?a=1&b=2', UrlKit::sortParameters('https://example.com/?b=2&a=1'));
        self::assertSame('https://example.com/~a%2F', UrlKit::normalizeEncoding('https://example.com/%7ea%2f'));
    }

    // ---------------------------------------------------------------- I. comparison

    public function testComparison(): void
    {
        $a = 'https://Example.com:443/docs/./intro?b=2&a=1#top';

        self::assertTrue(UrlKit::equals($a, $a));
        self::assertFalse(UrlKit::equals($a, 'https://example.com/docs/intro?b=2&a=1#top'));
        self::assertTrue(UrlKit::equivalent($a, 'https://example.com/docs/intro?b=2&a=1#top'));
        self::assertFalse(UrlKit::equivalent($a, 'https://example.com/docs/intro?a=1&b=2#top'));
        self::assertTrue(
            UrlKit::equivalent(
                $a,
                'https://example.com/docs/intro?a=1&b=2',
                ignoreQueryOrder: true,
                ignoreFragment: true,
            ),
        );
        self::assertTrue(UrlKit::contains($a, '/docs/'));
        self::assertTrue(UrlKit::startsWith($a, 'https://Example.com'));
        self::assertTrue(UrlKit::endsWith($a, '#top'));
        self::assertTrue(UrlKit::matches('https://api.example.com/v1/users', 'https://*.example.com/**'));
        self::assertFalse(UrlKit::matches('https://api.example.com.evil.com/', 'https://*.example.com/**'));
        self::assertTrue(UrlKit::comparePath($a, '/docs/intro'));
        self::assertTrue(UrlKit::compareOrigin($a, 'https://example.com'));
        self::assertFalse(UrlKit::compareQuery($a, '/?a=1&b=2'));
        self::assertTrue(UrlKit::compareQuery($a, '/?a=1&b=2', ignoreOrder: true));
        self::assertSame(
            ['host' => ['from' => 'a.com', 'to' => 'b.com']],
            UrlKit::diff('https://a.com/', 'https://b.com/'),
        );
    }

    public function testMakeReturnsABuilderSharingTheFacadeServices(): void
    {
        $builder = UrlKit::make('https://example.com/a');

        self::assertSame('https://example.com/a?x=1', $builder->setQuery('x', 1)->toString());
        self::assertFalse(UrlKit::make('/about')->isExternal(), 'The default base comes from the facade resolver.');
        self::assertTrue(UrlKit::make('https://evil.com/')->isExternal());
    }

    // ---------------------------------------------------------------- K. security

    public function testSecurity(): void
    {
        self::assertTrue(UrlKit::isSafeURL('https://example.com/'));
        self::assertFalse(UrlKit::isSafeURL('javascript:alert(1)'));
        self::assertFalse(UrlKit::isSafeURL('http://169.254.169.254/'));
        self::assertTrue(UrlKit::isSafeURL('http://localhost/', SecurityPolicy::forLinks()));
        self::assertSame([Violation::PrivateNetwork], UrlKit::checkURL('http://10.0.0.1/')->violations());
        self::assertSame('https://example.com/', UrlKit::safeURL('https://example.com/'));
        self::assertSame('#', UrlKit::safeURL('data:text/html,x', '#'));
        self::assertSame('https://example.com/', UrlKit::assertSafeURL('https://example.com/'));
        self::assertTrue(UrlKit::isAllowedScheme('https://example.com'));
        self::assertFalse(UrlKit::isAllowedScheme('ftp://example.com'));
        self::assertTrue(UrlKit::isAllowedHost('https://api.example.com', ['*.example.com']));
        self::assertTrue(UrlKit::isBlockedHost('http://10.1.1.1', ['10.0.0.0/8']));
        self::assertSame('https://example.com/a%20b', UrlKit::sanitizeURL(' https://user:pw@example.com/a b '));
        self::assertNull(UrlKit::sanitizeURL("java\tscript:alert(1)"));
        self::assertTrue(UrlKit::isPrivateHost('http://[::ffff:127.0.0.1]/'));
        self::assertTrue(UrlKit::isPublicHost('https://example.com'));
        self::assertTrue(UrlKit::validateIPAddress('8.8.8.8'));
        self::assertFalse(UrlKit::validateIPAddress('10.0.0.1'));
        self::assertTrue(UrlKit::validateIPAddress('10.0.0.1', allowPrivate: true));
        self::assertTrue(UrlKit::isLoopback('http://0x7f.1/'));
    }

    public function testAssertSafeURLThrows(): void
    {
        $this->expectException(UnsafeURLException::class);

        UrlKit::assertSafeURL('vbscript:msgbox(1)');
    }

    public function testRedirectsDefaultToTheApplicationHost(): void
    {
        self::assertTrue(UrlKit::isSafeRedirect('/account'));
        self::assertTrue(UrlKit::isSafeRedirect('https://example.com/app/x'));
        self::assertFalse(UrlKit::isSafeRedirect('https://evil.com/'));
        self::assertTrue(UrlKit::isSafeRedirect('https://partner.org/', ['partner.org']));
        self::assertTrue(UrlKit::isSafeRedirect('https://other.com/', base: 'https://other.com'));
        self::assertSame('/account', UrlKit::safeRedirect('/account'));
        self::assertSame('/', UrlKit::safeRedirect('//evil.com'));
        self::assertSame('/home', UrlKit::safeRedirect('https://evil.com', '/home'));
    }

    public function testRedirectsWithoutRootOnlyAllowHostlessTargets(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        self::assertTrue(UrlKit::isSafeRedirect('/account'));
        self::assertFalse(UrlKit::isSafeRedirect('https://example.com/'));
    }

    public function testSecurityUsesConfiguredPolicyAndResolver(): void
    {
        $dns = new FakeDNSResolver(['hooks.example.com' => ['10.0.0.9'], 'api.example.com' => ['93.184.216.34']]);
        UrlKit::useServices(
            Services::create(new Config(securityPolicy: SecurityPolicy::forOutboundRequests(), dnsResolver: $dns)),
        );

        self::assertFalse(UrlKit::isSafeURL('https://example.com:8443/'), 'Configured policy restricts ports.');
        self::assertSame(
            [Violation::ResolvesToPrivateNetwork],
            UrlKit::checkResolved('https://hooks.example.com/')->violations(),
        );
        self::assertSame(['93.184.216.34'], UrlKit::checkResolved('https://api.example.com/')->resolvedAddresses());
        self::assertSame(['hooks.example.com', 'api.example.com'], $dns->lookups);
    }

    // ---------------------------------------------------------------- configuration

    public function testCustomServicesAndConfig(): void
    {
        UrlKit::useServices(Services::create(new Config(trackingParameters: ['ref'])));

        self::assertSame(
            'https://example.com/?utm_source=x',
            UrlKit::removeTrackingParameters('https://example.com/?ref=a&utm_source=x'),
        );
    }

    public function testSetResolverKeepsOtherServices(): void
    {
        $before = UrlKit::services();
        $resolver = new class () implements URLResolverInterface {
            public function current(): ?string
            {
                return 'https://fixed.test/now';
            }

            public function full(): ?string
            {
                return 'https://fixed.test/now?x=1';
            }

            public function previous(): ?string
            {
                return null;
            }

            public function root(): ?string
            {
                return 'https://fixed.test';
            }
        };

        UrlKit::setResolver($resolver);

        self::assertSame($resolver, UrlKit::resolver());
        self::assertSame($before->domains, UrlKit::services()->domains, 'The parsed Public Suffix List is reused.');
        self::assertSame('https://fixed.test/now', UrlKit::current());
        self::assertSame('https://fixed.test/a', UrlKit::to('a'));
    }

    public function testDefaultServicesUseTheNativeResolver(): void
    {
        UrlKit::useServices(null);

        self::assertInstanceOf(NativeURLResolver::class, UrlKit::resolver());
    }

    public function testAcceptsStringableAndComponents(): void
    {
        $components = URLComponents::fromString('https://example.com/a?x=1');

        self::assertSame('https://example.com/a?x=2', UrlKit::setQuery($components, 'x', 2));
        self::assertTrue(UrlKit::isValid($components));
        self::assertSame('example.com', UrlKit::host($components));
    }

    public function testInvalidInputThrowsForNonPredicates(): void
    {
        $this->expectException(InvalidURLException::class);

        UrlKit::setQuery('https://exa mple.com', 'a', 1);
    }
}
