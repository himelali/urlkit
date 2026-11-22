<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Managers\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    private Normalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new Normalizer();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizations(): iterable
    {
        yield 'readme example' => ['HTTPS://Example.COM:443/products?id=10', 'https://example.com/products?id=10'];
        yield 'default http port' => ['http://example.com:80/', 'http://example.com/'];
        yield 'non-default port kept' => ['http://example.com:8080/', 'http://example.com:8080/'];
        yield 'empty path becomes slash' => ['https://example.com', 'https://example.com/'];
        yield 'empty path kept for unknown scheme' => ['myapp://open', 'myapp://open'];
        yield 'dot segments' => ['https://example.com/a/./b/../c', 'https://example.com/a/c'];
        yield 'escape case' => ['https://example.com/%7euser/a%2fb', 'https://example.com/~user/a%2Fb'];
        yield 'unreserved escapes decoded' => [
            'https://example.com/%41%2D%5F?q=%7E#%61',
            'https://example.com/A-_?q=~#a',
        ];
        yield 'iri encoded' => [
            'https://example.com/ঢাকা?q=café',
            'https://example.com/%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE?q=caf%C3%A9',
        ];
        yield 'ipv6 compressed' => ['http://[2001:DB8:0:0:0:0:0:1]:80/', 'http://[2001:db8::1]/'];
        yield 'query order kept' => ['https://example.com/?b=2&a=1', 'https://example.com/?b=2&a=1'];
        yield 'fragment kept' => ['https://example.com/#Top', 'https://example.com/#Top'];
        yield 'trailing slash kept' => ['https://example.com/a/', 'https://example.com/a/'];
        yield 'duplicate slashes kept' => ['https://example.com/a//b', 'https://example.com/a//b'];
        yield 'www kept' => ['https://www.example.com/', 'https://www.example.com/'];
        yield 'empty query kept' => ['https://example.com/?', 'https://example.com/?'];
        yield 'relative path dots kept' => ['../a/./b', '../a/./b'];
        yield 'absolute relative reference' => ['/a/../b', '/b'];
        yield 'credentials escapes' => ['https://J%6fhn:p%40ss@example.com/', 'https://John:p%40ss@example.com/'];
    }

    #[DataProvider('normalizations')]
    public function testNormalize(string $input, string $expected): void
    {
        self::assertSame($expected, $this->normalizer->normalize($input)->toString());
    }

    #[DataProvider('normalizations')]
    public function testNormalizeIsIdempotent(string $input, string $expected): void
    {
        self::assertSame($expected, $this->normalizer->normalize($expected)->toString());
        self::assertTrue($this->normalizer->isNormalized($expected));
    }

    public function testIsNormalized(): void
    {
        self::assertFalse($this->normalizer->isNormalized('HTTPS://example.com/'));
        self::assertFalse($this->normalizer->isNormalized('not a url'));
        self::assertTrue($this->normalizer->isNormalized('https://example.com/a?b#c'));
    }

    public function testCanonicalize(): void
    {
        $url = 'HTTPS://Example.COM:443//a//b/./c/?utm_source=x&b=2&fbclid=y&a=1#frag';

        self::assertSame('https://example.com/a/b/c/?b=2&a=1', $this->normalizer->canonicalize($url)->toString());
        self::assertSame(
            'https://example.com/a/b/c/?a=1&b=2',
            $this->normalizer->canonicalize($url, sortQuery: true)->toString(),
        );
    }

    public function testCanonicalizeIsIdempotentWhenDotSegmentsMeetDuplicateSlashes(): void
    {
        // Found by PropertyTest: the slash guard left by dot-segment removal was collapsed afterwards.
        $once = $this->normalizer->canonicalize('urn:/a:b/..//@');

        self::assertSame('urn:/@', $once->toString());
        self::assertSame($once->toString(), $this->normalizer->canonicalize($once)->toString());
    }

    public function testCanonicalizeDropsEmptyQueryAfterRemovingTracking(): void
    {
        self::assertSame(
            'https://example.com/',
            $this->normalizer->canonicalize('https://example.com/?utm_source=x&UTM_MEDIUM=y')->toString(),
        );
        self::assertSame('https://example.com/', $this->normalizer->canonicalize('https://example.com/?')->toString());
    }

    #[RequiresPhpExtension('intl')]
    public function testCanonicalizeConvertsHostToPunycode(): void
    {
        self::assertSame('https://xn--bcher-kva.de/', $this->normalizer->canonicalize('https://Bücher.de')->toString());
    }

    #[RequiresPhpExtension('intl')]
    public function testToAsciiHost(): void
    {
        self::assertSame(
            'https://xn--bcher-kva.de/a',
            $this->normalizer->toAsciiHost('https://bücher.de/a')->toString(),
        );
        self::assertSame(
            'https://Example.com/a',
            $this->normalizer->toAsciiHost('https://Example.com/a')->toString(),
            'ASCII hosts are untouched.',
        );
        self::assertSame('/a', $this->normalizer->toAsciiHost('/a')->toString());
    }

    #[RequiresPhpExtension('intl')]
    public function testLowercaseHostHandlesUnicode(): void
    {
        self::assertSame('https://bücher.de/', $this->normalizer->lowercaseHost('https://BÜCHER.de/')->toString());
    }

    public function testIsCanonical(): void
    {
        self::assertTrue($this->normalizer->isCanonical('https://example.com/a?b=1'));
        self::assertFalse($this->normalizer->isCanonical('https://example.com/a?b=1#x'));
        self::assertFalse($this->normalizer->isCanonical('https://example.com/a?b=1&a=2', sortQuery: true));
        self::assertTrue($this->normalizer->isCanonical('https://example.com/a?b=1&a=2'));
        self::assertFalse($this->normalizer->isCanonical('http://[invalid'));
    }

    public function testIndividualSteps(): void
    {
        $n = $this->normalizer;

        self::assertSame('https://EXAMPLE.com', $n->normalizeScheme('HTTPS://EXAMPLE.com')->toString());
        self::assertSame('HTTPS://example.com', $n->lowercaseHost('HTTPS://EXAMPLE.com')->toString());
        self::assertSame('https://example.com/', $n->removeDefaultPort('https://example.com:443/')->toString());
        self::assertSame('https://example.com:80/', $n->removeDefaultPort('https://example.com:80/')->toString());
        self::assertSame(
            'https://example.com/a/b',
            $n->removeDuplicateSlashes('https://example.com//a///b')->toString(),
        );
        self::assertSame('https://example.com/a/c', $n->removeDotSegments('https://example.com/a/b/../c')->toString());
        self::assertSame('https://example.com/a', $n->removeFragment('https://example.com/a#x')->toString());
        self::assertSame('https://example.com/?a=1&b=2', $n->sortQuery('https://example.com/?b=2&a=1')->toString());
        self::assertSame('https://example.com/', $n->sortQuery('https://example.com/')->toString());
    }

    public function testRemoveDotSegmentsWithoutAuthorityNeverCreatesAnAuthority(): void
    {
        $url = $this->normalizer->removeDotSegments('/a/..//evil.com');

        self::assertNull($url->host());
        self::assertSame('/.//evil.com', $url->toString());
    }

    public function testWww(): void
    {
        $n = $this->normalizer;

        self::assertSame('https://example.com/', $n->removeWWW('https://WWW.example.com/')->toString());
        self::assertSame('https://www2.example.com/', $n->removeWWW('https://www2.example.com/')->toString());
        self::assertSame('https://www.example.com/', $n->addWWW('https://example.com/')->toString());
        self::assertSame('https://www.example.com/', $n->addWWW('https://www.example.com/')->toString());
        self::assertSame('http://localhost/', $n->addWWW('http://localhost/')->toString());
        self::assertSame('http://app.localhost/', $n->addWWW('http://app.localhost/')->toString());
        self::assertSame('http://127.0.0.1/', $n->addWWW('http://127.0.0.1/')->toString());
        self::assertSame('http://[::1]/', $n->addWWW('http://[::1]/')->toString());
        self::assertSame('/path', $n->addWWW('/path')->toString());
    }

    public function testEmptyQueryAndParameters(): void
    {
        $n = $this->normalizer;

        self::assertSame('https://example.com/', $n->removeEmptyQuery('https://example.com/?')->toString());
        self::assertSame('https://example.com/?a=', $n->removeEmptyQuery('https://example.com/?a=')->toString());
        self::assertSame(
            'https://example.com/?b=1',
            $n->removeEmptyParameters('https://example.com/?a=&b=1&c')->toString(),
        );
        self::assertSame('https://example.com/', $n->removeEmptyParameters('https://example.com/?a=&c')->toString());
    }

    public function testTrackingParameters(): void
    {
        $n = $this->normalizer;

        self::assertSame(
            'https://example.com/?id=5&page=2',
            $n->removeTrackingParameters(
                'https://example.com/?utm_source=a&id=5&gclid=x&page=2&fbclid=y&mtm_campaign=z',
            )->toString(),
        );
        self::assertSame(
            'https://example.com/?utm_source=a',
            $n->removeTrackingParameters('https://example.com/?utm_source=a&ref=x', ['ref'])->toString(),
        );
        self::assertTrue($n->isTrackingParameter('UTM_Campaign'));
        self::assertTrue($n->isTrackingParameter('fbclid'));
        self::assertFalse($n->isTrackingParameter('utm'));
        self::assertFalse($n->isTrackingParameter('page'));
        self::assertSame(Normalizer::DEFAULT_TRACKING_PARAMETERS, $n->trackingParameters());
    }

    public function testCustomTrackingParametersViaConstructor(): void
    {
        $n = new Normalizer(trackingParameters: ['ref', 'aff_*']);

        self::assertSame(
            'https://example.com/?utm_source=x',
            $n->removeTrackingParameters('https://example.com/?ref=a&aff_id=1&utm_source=x')->toString(),
        );
    }
}
