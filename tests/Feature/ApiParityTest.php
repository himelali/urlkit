<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The static and fluent APIs share one implementation, so the same operation must give the same
 * result through both, for every input.
 */
final class ApiParityTest extends TestCase
{
    protected function setUp(): void
    {
        UrlKit::setResolver(new NativeURLResolver([], root: 'https://example.com'));
    }

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function urls(): iterable
    {
        yield 'messy absolute' => [
            'HTTPS://User:pw@WWW.Example.COM:443//a/./b/../c/?utm_source=x&b=2&a=1&e=&tags[]=t#Frag',
        ];
        yield 'relative' => ['../docs/./guide?x=1'];
        yield 'ipv6' => ['http://[2001:DB8::1]:80/p?q'];
        yield 'unicode' => ['https://example.com/ঢাকা?q=café'];
        yield 'empty query' => ['https://example.com/?'];
        yield 'bare' => ['https://example.com'];
    }

    /**
     * Pairs of [static call, fluent call] that must agree.
     *
     * @return array<string, array{callable(string): mixed, callable(UrlKitBuilder): mixed}>
     */
    private static function operations(): array
    {
        return [
            'normalize' => [
                static fn (string $u) => UrlKit::normalize($u),
                static fn (UrlKitBuilder $b) => $b->normalize()->toString(),
            ],
            'canonicalize' => [
                static fn (string $u) => UrlKit::canonicalize($u, true),
                static fn (UrlKitBuilder $b) => $b->canonicalize(true)->toString(),
            ],
            'toCanonical' => [
                static fn (string $u) => UrlKit::canonical($u),
                static fn (UrlKitBuilder $b) => $b->toCanonical(),
            ],
            'setQuery' => [
                static fn (string $u) => UrlKit::setQuery($u, 'page', 2),
                static fn (UrlKitBuilder $b) => $b->setQuery('page', 2)->toString(),
            ],
            'addQuery' => [
                static fn (string $u) => UrlKit::addQuery($u, ['a' => [1, 2]]),
                static fn (UrlKitBuilder $b) => $b->addQuery(['a' => [1, 2]])->toString(),
            ],
            'removeQuery' => [
                static fn (string $u) => UrlKit::removeQuery($u, ['b', 'tags']),
                static fn (UrlKitBuilder $b) => $b->withoutQuery(['b', 'tags'])->toString(),
            ],
            'mergeQuery' => [
                static fn (string $u) => UrlKit::mergeQuery($u, ['tags' => ['u']]),
                static fn (UrlKitBuilder $b) => $b->mergeQuery(['tags' => ['u']])->toString(),
            ],
            'sortQuery' => [
                static fn (string $u) => UrlKit::sortQuery($u),
                static fn (UrlKitBuilder $b) => $b->sortQuery()->toString(),
            ],
            'getQueries' => [
                static fn (string $u) => UrlKit::getQueries($u),
                static fn (UrlKitBuilder $b) => $b->getQueries(),
            ],
            'appendPath' => [
                static fn (string $u) => UrlKit::appendPath($u, 'x y'),
                static fn (UrlKitBuilder $b) => $b->appendPath('x y')->toString(),
            ],
            'prependPath' => [
                static fn (string $u) => UrlKit::prependPath($u, 'v1'),
                static fn (UrlKitBuilder $b) => $b->prependPath('v1')->toString(),
            ],
            'cleanPath' => [
                static fn (string $u) => UrlKit::cleanPath($u),
                static fn (UrlKitBuilder $b) => $b->cleanPath()->toString(),
            ],
            'withPath' => [
                static fn (string $u) => UrlKit::withPath($u, 'new path'),
                static fn (UrlKitBuilder $b) => $b->withPath('new path')->toString(),
            ],
            'withQuery' => [
                static fn (string $u) => UrlKit::withQuery($u, '?q=a b'),
                static fn (UrlKitBuilder $b) => $b->withQuery('?q=a b')->toString(),
            ],
            'withFragment' => [
                static fn (string $u) => UrlKit::withFragment($u, '#a b'),
                static fn (UrlKitBuilder $b) => $b->withFragment('#a b')->toString(),
            ],
            'removeTracking' => [
                static fn (string $u) => UrlKit::removeTrackingParameters($u),
                static fn (UrlKitBuilder $b) => $b->removeTrackingParameters()->toString(),
            ],
            'removeWWW' => [
                static fn (string $u) => UrlKit::removeWWW($u),
                static fn (UrlKitBuilder $b) => $b->removeWWW()->toString(),
            ],
            'hostname' => [
                static fn (string $u) => UrlKit::hostname($u),
                static fn (UrlKitBuilder $b) => $b->hostname(),
            ],
            'domain' => [static fn (string $u) => UrlKit::domain($u), static fn (UrlKitBuilder $b) => $b->domain()],
            'origin' => [static fn (string $u) => UrlKit::origin($u), static fn (UrlKitBuilder $b) => $b->origin()],
            'segments' => [
                static fn (string $u) => UrlKit::segments($u),
                static fn (UrlKitBuilder $b) => $b->segments(),
            ],
            'isValid' => [static fn (string $u) => UrlKit::isValid($u), static fn (UrlKitBuilder $b) => $b->isValid()],
            'isSecure' => [
                static fn (string $u) => UrlKit::isSecure($u),
                static fn (UrlKitBuilder $b) => $b->isSecure(),
            ],
            'isLocal' => [static fn (string $u) => UrlKit::isLocal($u), static fn (UrlKitBuilder $b) => $b->isLocal()],
            'isExternal' => [
                static fn (string $u) => UrlKit::isExternal($u),
                static fn (UrlKitBuilder $b) => $b->isExternal(),
            ],
            'equivalent' => [
                static fn (string $u) => UrlKit::equivalent($u, 'https://www.example.com/c/'),
                static fn (UrlKitBuilder $b) => $b->equivalent('https://www.example.com/c/'),
            ],
            'matches' => [
                static fn (string $u) => UrlKit::matches($u, '**example**'),
                static fn (UrlKitBuilder $b) => $b->matches('**example**'),
            ],
            'diff' => [
                static fn (string $u) => UrlKit::diff($u, 'https://example.com/'),
                static fn (UrlKitBuilder $b) => $b->diff('https://example.com/'),
            ],
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        foreach (self::urls() as $urlName => [$url]) {
            foreach (array_keys(self::operations()) as $operation) {
                yield $operation . ' / ' . $urlName => [$operation, $url];
            }
        }
    }

    #[DataProvider('cases')]
    public function testStaticAndFluentApisAgree(string $operation, string $url): void
    {
        [$static, $fluent] = self::operations()[$operation];

        self::assertSame($static($url), $fluent(UrlKitBuilder::make($url)));
    }

    public function testBothApisUseTheSameServiceInstances(): void
    {
        $services = UrlKit::services();
        $builder = UrlKit::make('https://example.com');

        $property = (new \ReflectionClass(UrlKitBuilder::class))->getProperty('services');

        self::assertSame($services, $property->getValue($builder));
    }
}
