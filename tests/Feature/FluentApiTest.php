<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\TestCase;

final class FluentApiTest extends TestCase
{
    private const URL = 'https://john:secret@Shop.Example.co.uk:8443/catalog/my%20item.PDF'
        . '?page=2&tags[]=a&utm_source=x#reviews';

    protected function setUp(): void
    {
        UrlKit::setResolver(new NativeURLResolver([], root: 'https://example.com/app'));
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    public function testBriefExample(): void
    {
        $url = UrlKitBuilder::make('https://example.com/products?page=1&sort=latest')
            ->withHost('shop.example.com')
            ->withPath('/api/v1/products')
            ->addQuery('category', 'electronics')
            ->setQuery('page', 2)
            ->withoutQuery(['sort'])
            ->withFragment('featured')
            ->normalize()
            ->toString();

        self::assertSame('https://shop.example.com/api/v1/products?page=2&category=electronics#featured', $url);
    }

    public function testBriefImmutabilityExample(): void
    {
        $original = UrlKitBuilder::make('https://example.com?page=1');
        $modified = $original->setQuery('page', 2);

        self::assertSame('https://example.com?page=1', $original->toString());
        self::assertSame('https://example.com?page=2', $modified->toString());
    }

    // ---------------------------------------------------------------- factories

    public function testFactories(): void
    {
        self::assertSame('', UrlKitBuilder::make()->toString());
        self::assertSame('https://example.com/a', UrlKitBuilder::make('https://example.com/a')->toString());
        self::assertSame(
            'https://example.com/a',
            UrlKitBuilder::from(URLComponents::fromString('https://example.com/a'))->toString(),
        );
        self::assertSame(
            'https://example.com/a%20b?x=1',
            UrlKitBuilder::from(
                ['scheme' => 'https', 'host' => 'example.com', 'path' => '/a b', 'query' => ['x' => 1]],
            )->toString(),
        );
        self::assertSame(
            'https://example.com/a',
            UrlKitBuilder::from(UrlKitBuilder::make('https://example.com/a'))->toString(),
        );
        self::assertSame('https://example.com/a', UrlKitBuilder::parse('https://example.com/a')?->toString());
        self::assertNull(UrlKitBuilder::parse('https://exa mple.com'));
        self::assertSame('https://example.com/x', UrlKit::make('https://example.com/x')->toString());
    }

    public function testMakeRejectsInvalidUrls(): void
    {
        $this->expectException(InvalidURLException::class);

        UrlKitBuilder::make("https://example.com/\r\n");
    }

    public function testFromRejectsInvalidParts(): void
    {
        $this->expectException(URLException::class);

        UrlKitBuilder::from(['nope' => 'x']);
    }

    public function testBuilderKeepsTheServicesItWasCreatedWith(): void
    {
        $custom = Services::create(new Config(trackingParameters: ['ref']));
        $builder = UrlKitBuilder::make('https://example.com/?ref=a&utm_source=b', $custom);

        UrlKit::useServices(null);

        self::assertSame('https://example.com/?utm_source=b', $builder->removeTrackingParameters()->toString());
        self::assertSame(
            'https://example.com/?ref=a',
            UrlKitBuilder::make('https://example.com/?ref=a&utm_source=b')->removeTrackingParameters()->toString(),
        );
        self::assertSame(
            'https://example.com/?utm_source=b',
            UrlKitBuilder::from($builder, $custom)->removeTrackingParameters()->toString(),
        );
    }

    // ---------------------------------------------------------------- export

    public function testExport(): void
    {
        $b = UrlKitBuilder::make('HTTPS://Example.com:443/a/./b?utm_source=x&page=2#top');

        self::assertSame('HTTPS://Example.com:443/a/./b?utm_source=x&page=2#top', $b->toString());
        self::assertSame($b->toString(), $b->value());
        self::assertSame($b->toString(), (string) $b);
        self::assertSame('"HTTPS:\/\/Example.com:443\/a\/.\/b?utm_source=x&page=2#top"', json_encode($b));
        self::assertSame('https://example.com/a/b?page=2', $b->toCanonical());
        self::assertSame(
            [
                'scheme' => 'HTTPS',
                'user' => null,
                'pass' => null,
                'host' => 'Example.com',
                'port' => 443,
                'path' => '/a/./b',
                'query' => 'utm_source=x&page=2',
                'fragment' => 'top',
            ],
            $b->toArray(),
        );
        self::assertSame(
            '{"scheme":"HTTPS","user":null,"pass":null,"host":"Example.com","port":443,'
            . '"path":"/a/./b","query":"utm_source=x&page=2","fragment":"top"}',
            $b->toJson(),
        );
        self::assertInstanceOf(URLComponents::class, $b->toComponents());
        self::assertSame(['utm_source' => 'x', 'page' => '2'], $b->toQueryArray());
        self::assertSame(['a', '.', 'b'], $b->toPathSegments());
    }

    public function testToCanonicalWithSortedQuery(): void
    {
        self::assertSame(
            'https://example.com/?a=1&b=2',
            UrlKitBuilder::make('https://example.com/?b=2&a=1')->toCanonical(sortQuery: true),
        );
    }

    // ---------------------------------------------------------------- getters

    public function testGetters(): void
    {
        $b = UrlKitBuilder::make(self::URL);

        self::assertSame('https', $b->scheme());
        self::assertSame('Shop.Example.co.uk', $b->host());
        self::assertSame('shop.example.co.uk', $b->hostname());
        self::assertSame(8443, $b->port());
        self::assertSame(443, UrlKitBuilder::make('https://example.com')->port(effective: true));
        self::assertSame('/catalog/my%20item.PDF', $b->path());
        self::assertSame('page=2&tags[]=a&utm_source=x', $b->query());
        self::assertSame('reviews', $b->fragment());
        self::assertSame('john', $b->username());
        self::assertSame('secret', $b->password());
        self::assertSame('https://shop.example.co.uk:8443', $b->origin());
        self::assertNull(UrlKitBuilder::make('/relative')->origin());
        self::assertSame('john:secret@Shop.Example.co.uk:8443', $b->authority());
        self::assertSame('example.co.uk', $b->domain());
        self::assertSame(['catalog', 'my item.PDF'], $b->pathSegments());
        self::assertSame(['catalog', 'my item.PDF'], $b->segments());
        self::assertSame('catalog', $b->segment(1));
        self::assertSame('x', $b->segment(9, 'x'));
        self::assertSame('my item.PDF', $b->filename());
        self::assertSame('PDF', $b->extension());
        self::assertSame(['page' => '2', 'tags' => ['a'], 'utm_source' => 'x'], $b->queryParameters());
    }

    // ---------------------------------------------------------------- setters

    public function testSetters(): void
    {
        $b = UrlKitBuilder::make('https://example.com:8080/a?x=1#f');

        self::assertSame('http://example.com:8080/a?x=1#f', $b->withScheme('http')->toString());
        self::assertSame('https://shop.example.com:8080/a?x=1#f', $b->withHost('shop.example.com')->toString());
        self::assertSame('https://example.com:9000/a?x=1#f', $b->withPort(9000)->toString());
        self::assertSame('https://example.com/a?x=1#f', $b->withoutPort()->toString());
        self::assertSame('https://example.com:8080/my%20docs?x=1#f', $b->withPath('my docs')->toString());
        self::assertSame('https://example.com:8080/a?page=2#f', $b->withQuery(['page' => 2])->toString());
        self::assertSame('https://example.com:8080/a?x=1#part%201', $b->withFragment('part 1')->toString());
        self::assertSame('https://example.com:8080/a?x=1', $b->withoutFragment()->toString());
        self::assertSame(
            'https://me%40x.com:p%40ss@example.com:8080/a?x=1#f',
            $b->withCredentials('me@x.com', 'p@ss')->toString(),
        );
        self::assertSame(
            'https://example.com:8080/a?x=1#f',
            $b->withCredentials('me', 'pw')->withoutCredentials()->toString(),
        );
    }

    public function testBuildingFromScratch(): void
    {
        $url = UrlKitBuilder::make()
            ->withScheme('https')
            ->withHost('api.example.com')
            ->withPath('v2/users')
            ->setQuery(['page' => 1, 'per_page' => 50])
            ->withFragment('results');

        self::assertSame('https://api.example.com/v2/users?page=1&per_page=50#results', $url->toString());
    }

    // ---------------------------------------------------------------- query

    public function testQuery(): void
    {
        $b = UrlKitBuilder::make('https://example.com/p?page=1&sort=latest&tags[]=a');

        self::assertSame('https://example.com/p?page=1&sort=latest&tags[]=a&q=x', $b->addQuery('q', 'x')->toString());
        self::assertSame('https://example.com/p?page=2&sort=latest&tags[]=a', $b->setQuery('page', 2)->toString());
        self::assertSame(['a', 'b'], $b->mergeQuery(['tags' => [1 => 'b']])->getQuery('tags'));
        self::assertSame(
            'https://example.com/p?page=5&sort=latest&tags[]=a',
            $b->updateQuery(['page' => 5, 'new' => 1])->toString(),
        );
        self::assertSame('https://example.com/p?z=1', $b->replaceQuery(['z' => 1])->toString());
        self::assertSame('https://example.com/p?page=1&tags[]=a', $b->withoutQuery('sort')->toString());
        self::assertSame('https://example.com/p?page=1', $b->withoutQuery(['sort', 'tags'])->toString());
        self::assertSame('https://example.com/p', $b->withoutQuery()->toString());
        self::assertSame('https://example.com/p', $b->clearQuery()->toString());
        self::assertTrue($b->hasQuery());
        self::assertTrue($b->hasQuery('tags'));
        self::assertFalse($b->hasQuery('nope'));
        self::assertFalse($b->clearQuery()->hasQuery());
        self::assertSame('latest', $b->getQuery('sort'));
        self::assertSame('d', $b->getQuery('missing', 'd'));
        self::assertSame(['page' => '1', 'sort' => 'latest', 'tags' => ['a']], $b->getQueries());
        self::assertSame(['page', 'sort', 'tags'], $b->queryKeys());
        self::assertSame(3, $b->queryCount());
        self::assertSame('page=1&sort=latest&tags[]=a', $b->queryString());
        self::assertSame('https://example.com/p?sort=latest', $b->onlyQuery(['sort'])->toString());
        self::assertSame('https://example.com/p?tags[]=a', $b->exceptQuery(['page', 'sort'])->toString());
        self::assertSame(
            'https://example.com/p?page=1',
            $b->filterQuery(static fn (mixed $v, string $k): bool => $k === 'page')->toString(),
        );
        self::assertSame(
            'https://example.com/p?page=1&sort=latest&tags[]=a',
            UrlKitBuilder::make('https://example.com/p?tags[]=a&sort=latest&page=1')->sortQuery()->toString(),
        );
        self::assertSame('https://example.com/p?page=1&tags[]=a', $b->toggleQuery('sort')->toString());
        self::assertSame(
            'https://example.com/p?page=1&order=latest&tags[]=a',
            $b->renameQuery('sort', 'order')->toString(),
        );
    }

    // ---------------------------------------------------------------- path

    public function testPath(): void
    {
        $b = UrlKitBuilder::make('https://example.com/api/v1/users/');

        self::assertSame('https://example.com/api/v1/users/42/posts', $b->appendPath('42', 'posts')->toString());
        self::assertSame('https://example.com/api/v1/users/42', $b->addPath('42')->toString());
        self::assertSame('https://example.com/en/api/v1/users/', $b->prependPath('en')->toString());
        self::assertSame('https://example.com/api/users/', $b->removePath('v1')->toString());
        self::assertSame('https://example.com/api/v2/users/', $b->replacePath('v1', 'v2')->toString());
        self::assertSame(
            'https://example.com/a/c',
            UrlKitBuilder::make('https://example.com/a/./b/../%63')->normalizePath()->toString(),
        );
        self::assertSame(
            'https://example.com/a/b',
            UrlKitBuilder::make('https://example.com//a//b/')->cleanPath()->toString(),
        );
        self::assertSame('https://example.com/api/v1/users', $b->trimPath()->toString());
        self::assertSame(
            'https://example.com/a%20b',
            UrlKitBuilder::make('https://example.com/x')->withPath('a b')->encodePath()->toString(),
        );
        self::assertSame('/my file', UrlKitBuilder::make('https://example.com/my%20file')->decodePath());
        self::assertSame('/a', UrlKitBuilder::make('a')->addLeadingSlash()->toString());
        self::assertSame('a', UrlKitBuilder::make('/a')->removeLeadingSlash()->toString());
        self::assertSame('https://example.com/api/v1/users', $b->removeTrailingSlash()->toString());
        self::assertSame(
            'https://example.com/a/',
            UrlKitBuilder::make('https://example.com/a')->addTrailingSlash()->toString(),
        );
        self::assertTrue($b->pathStartsWith('/api'));
        self::assertTrue($b->pathEndsWith('users/'));
        self::assertTrue($b->pathContains('v1/users'));
        self::assertSame(3, $b->pathDepth());
    }

    // ---------------------------------------------------------------- normalization

    public function testNormalization(): void
    {
        $b = UrlKitBuilder::make('HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&b=2&e=#frag');

        self::assertSame('https://www.example.com//a/b/?utm_source=x&b=2&e=#frag', $b->normalize()->toString());
        self::assertSame('https://www.example.com/a/b/?b=2&e=', $b->canonicalize()->toString());
        self::assertSame('https://www.example.com/a/b/?b=2&e=', $b->canonicalize(sortQuery: true)->toString());
        self::assertSame(
            'HTTPS://www.example.com:443//a/./b/?utm_source=x&b=2&e=#frag',
            $b->lowercaseHost()->toString(),
        );
        self::assertSame(
            'https://WWW.Example.COM:443//a/./b/?utm_source=x&b=2&e=#frag',
            $b->normalizeScheme()->toString(),
        );
        self::assertSame(
            'HTTPS://WWW.Example.COM//a/./b/?utm_source=x&b=2&e=#frag',
            $b->removeDefaultPort()->toString(),
        );
        self::assertSame(
            'HTTPS://WWW.Example.COM:443/a/./b/?utm_source=x&b=2&e=#frag',
            $b->removeDuplicateSlashes()->toString(),
        );
        self::assertSame(
            'HTTPS://WWW.Example.COM:443//a/b/?utm_source=x&b=2&e=#frag',
            $b->removeDotSegments()->toString(),
        );
        self::assertSame('HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&b=2&e=', $b->removeFragment()->toString());
        self::assertSame(
            'https://example.com/',
            UrlKitBuilder::make('https://example.com/?')->removeEmptyQuery()->toString(),
        );
        self::assertSame(
            'HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&b=2#frag',
            $b->removeEmptyParameters()->toString(),
        );
        self::assertSame('HTTPS://WWW.Example.COM:443//a/./b/?b=2&e=#frag', $b->removeTrackingParameters()->toString());
        self::assertSame(
            'HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&e=#frag',
            $b->removeTrackingParameters(['b'])->toString(),
        );
        self::assertSame('HTTPS://Example.COM:443//a/./b/?utm_source=x&b=2&e=#frag', $b->removeWWW()->toString());
        self::assertSame('https://www.example.com/', UrlKitBuilder::make('https://example.com/')->addWWW()->toString());
        self::assertSame(
            'https://example.com/~a%2F',
            UrlKitBuilder::make('https://example.com/%7ea%2f')->normalizeEncoding()->toString(),
        );
    }

    // ---------------------------------------------------------------- validation

    public function testValidation(): void
    {
        $b = UrlKitBuilder::make(self::URL);

        self::assertTrue($b->isValid());
        self::assertTrue($b->isValid(['https']));
        self::assertFalse($b->isValid(['http']));
        self::assertFalse(UrlKitBuilder::make('/relative')->isValid());
        self::assertTrue($b->isAbsolute());
        self::assertTrue(UrlKitBuilder::make('/a')->isRelative());
        self::assertTrue($b->isSecure());
        self::assertFalse($b->isHTTP());
        self::assertTrue($b->isHTTPS());
        self::assertTrue($b->isExternal());
        self::assertFalse($b->isInternal());
        self::assertTrue(UrlKitBuilder::make('/about')->isInternal());
        self::assertFalse($b->isExternal('https://shop.example.co.uk'));
        self::assertTrue($b->isSameOrigin('https://SHOP.example.co.uk:8443/other'));
        self::assertTrue($b->isSameDomain('https://www.example.co.uk'));
        self::assertTrue($b->isSameHost('https://shop.example.co.uk'));
        self::assertTrue($b->hasFragment());
        self::assertTrue($b->hasCredentials());
        self::assertTrue($b->hasPort());
        self::assertTrue($b->hasExtension('pdf'));
        self::assertFalse($b->isLocal());
        self::assertTrue(UrlKitBuilder::make('http://localhost:3000')->isLocal());
        self::assertFalse($b->isSameOrigin('https://exa mple.com'), 'Predicates never throw.');
    }

    public function testSecurity(): void
    {
        self::assertTrue(UrlKitBuilder::make('https://example.com/')->isSafe());
        self::assertFalse(UrlKitBuilder::make('https://example.com/')->withHost('127.0.0.1')->isSafe());
        self::assertTrue(
            UrlKitBuilder::make('http://127.0.0.1/')->isSafe((new SecurityPolicy())->withPrivateNetworks()),
        );
        self::assertSame(
            [Violation::SchemeNotAllowed, Violation::Credentials],
            UrlKitBuilder::make('ftp://example.com/')->withCredentials('u', 'p')->checkSecurity()->violations(),
        );
    }

    public function testIsExternalRequiresRootWhenNoBase(): void
    {
        UrlKit::setResolver(new NativeURLResolver([]));

        $this->expectException(URLException::class);
        UrlKit::make('https://example.com')->isExternal();
    }

    // ---------------------------------------------------------------- conditional

    public function testWhenAndUnless(): void
    {
        $b = UrlKitBuilder::make('https://example.com/');
        $addPage = static fn (UrlKitBuilder $u, mixed $page): UrlKitBuilder => $u->setQuery('page', $page);

        self::assertSame('https://example.com/?page=3', $b->when(3, $addPage)->toString());
        self::assertSame('https://example.com/', $b->when(0, $addPage)->toString());
        self::assertSame(
            'https://example.com/?page=1',
            $b->when(
                null,
                $addPage,
                static fn (UrlKitBuilder $u): UrlKitBuilder => $u->setQuery('page', 1),
            )->toString(),
        );
        self::assertSame(
            'https://example.com/?secure=1',
            $b->when(
                static fn (UrlKitBuilder $u): bool => $u->isHTTPS(),
                static fn (UrlKitBuilder $u): UrlKitBuilder => $u->setQuery('secure', 1),
            )->toString(),
        );
        self::assertSame(
            'https://example.com/',
            $b->when(true, static fn (): null => null)->toString(),
            'A null return keeps the builder.',
        );

        self::assertSame(
            'https://example.com/?guest=1',
            $b->unless(false, static fn (UrlKitBuilder $u): UrlKitBuilder => $u->setQuery('guest', 1))->toString(),
        );
        self::assertSame(
            'https://example.com/',
            $b->unless(true, static fn (UrlKitBuilder $u): UrlKitBuilder => $u->setQuery('guest', 1))->toString(),
        );
        self::assertSame(
            'https://example.com/?user=7',
            $b->unless(
                7,
                $addPage,
                static fn (UrlKitBuilder $u, mixed $id): UrlKitBuilder => $u->setQuery('user', $id),
            )->toString(),
        );
    }

    public function testTapPipeTransformThrough(): void
    {
        $b = UrlKitBuilder::make('https://example.com/');
        $seen = null;

        $tapped = $b->tap(static function (UrlKitBuilder $u) use (&$seen): void {
            $seen = $u->toString();
        });

        self::assertSame($b, $tapped);
        self::assertSame('https://example.com/', $seen);
        self::assertSame('example.com', $b->pipe(static fn (UrlKitBuilder $u): ?string => $u->host()));
        self::assertSame(
            'https://example.com/a',
            $b->transform(static fn (UrlKitBuilder $u): UrlKitBuilder => $u->appendPath('a'))->toString(),
        );
        self::assertSame('https://example.com/a?x=1', $b->through(
            static fn (UrlKitBuilder $u): UrlKitBuilder => $u->appendPath('a'),
            static fn (UrlKitBuilder $u): UrlKitBuilder => $u->setQuery('x', 1),
        )->toString());
        self::assertSame($b, $b->through());
    }

    public function testTransformRejectsNonBuilderResults(): void
    {
        $this->expectException(URLException::class);

        UrlKitBuilder::make('https://example.com')->transform(static fn (UrlKitBuilder $u): string => $u->toString());
    }

    // ---------------------------------------------------------------- comparison

    public function testComparison(): void
    {
        $b = UrlKitBuilder::make('https://Example.com:443/docs/./intro?b=2&a=1#top');

        self::assertTrue($b->equals('https://Example.com:443/docs/./intro?b=2&a=1#top'));
        self::assertFalse($b->equals('https://example.com/docs/intro?b=2&a=1#top'));
        self::assertTrue($b->equivalent('https://example.com/docs/intro?b=2&a=1#top'));
        self::assertTrue(
            $b->equivalent('https://example.com/docs/intro?a=1&b=2', ignoreQueryOrder: true, ignoreFragment: true),
        );
        self::assertTrue($b->equivalent(UrlKitBuilder::make('https://example.com/docs/intro?b=2&a=1#top')));
        self::assertTrue($b->contains('/docs/'));
        self::assertTrue($b->startsWith('https://Example.com'));
        self::assertTrue($b->endsWith('#top'));
        self::assertTrue($b->matches('https://Example.com:443/docs/**'));
        self::assertTrue($b->comparePath('/docs/intro'));
        self::assertTrue($b->compareQuery('/?a=1&b=2', ignoreOrder: true));
        self::assertTrue($b->compareOrigin('https://example.com'));
        self::assertSame(
            ['fragment' => ['from' => 'top', 'to' => null]],
            $b->diff('https://Example.com:443/docs/./intro?b=2&a=1'),
        );
    }

    public function testFacadeAcceptsBuilders(): void
    {
        $b = UrlKit::make('https://example.com/a?x=1');

        self::assertSame('https://example.com/a?x=2', UrlKit::setQuery($b, 'x', 2));
        self::assertTrue(UrlKit::isValid($b));
        self::assertTrue(UrlKit::equals($b, 'https://example.com/a?x=1'));
        self::assertSame('example.com', UrlKit::host($b));
    }
}
