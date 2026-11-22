<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\UrlKitBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Proves that every UrlKitBuilder transformation leaves the original untouched.
 */
final class ImmutabilityTest extends TestCase
{
    private const ORIGINAL = 'HTTPS://user:pw@WWW.Example.COM:443//api/./v1/users/?utm_source=x&page=1&sort=asc&e=#top';

    /**
     * Every public instance method of UrlKitBuilder that returns a builder.
     *
     * @return array<string, callable(UrlKitBuilder): UrlKitBuilder>
     */
    private static function transformations(): array
    {
        return [
            'withScheme' => static fn (UrlKitBuilder $b) => $b->withScheme('http'),
            'withHost' => static fn (UrlKitBuilder $b) => $b->withHost('other.com'),
            'withPort' => static fn (UrlKitBuilder $b) => $b->withPort(8080),
            'withoutPort' => static fn (UrlKitBuilder $b) => $b->withoutPort(),
            'withPath' => static fn (UrlKitBuilder $b) => $b->withPath('/x'),
            'withQuery' => static fn (UrlKitBuilder $b) => $b->withQuery(['a' => 1]),
            'withFragment' => static fn (UrlKitBuilder $b) => $b->withFragment('other'),
            'withoutFragment' => static fn (UrlKitBuilder $b) => $b->withoutFragment(),
            'withCredentials' => static fn (UrlKitBuilder $b) => $b->withCredentials('other', 'secret'),
            'withoutCredentials' => static fn (UrlKitBuilder $b) => $b->withoutCredentials(),
            'addQuery' => static fn (UrlKitBuilder $b) => $b->addQuery('q', 'x'),
            'setQuery' => static fn (UrlKitBuilder $b) => $b->setQuery('page', 2),
            'mergeQuery' => static fn (UrlKitBuilder $b) => $b->mergeQuery(['f' => ['a' => 1]]),
            'updateQuery' => static fn (UrlKitBuilder $b) => $b->updateQuery('page', 9),
            'replaceQuery' => static fn (UrlKitBuilder $b) => $b->replaceQuery(['z' => 1]),
            'withoutQuery' => static fn (UrlKitBuilder $b) => $b->withoutQuery(['sort']),
            'clearQuery' => static fn (UrlKitBuilder $b) => $b->clearQuery(),
            'onlyQuery' => static fn (UrlKitBuilder $b) => $b->onlyQuery(['page']),
            'exceptQuery' => static fn (UrlKitBuilder $b) => $b->exceptQuery(['page']),
            'filterQuery' => static fn (UrlKitBuilder $b) => $b->filterQuery(static fn (): bool => false),
            'sortQuery' => static fn (UrlKitBuilder $b) => $b->sortQuery(),
            'toggleQuery' => static fn (UrlKitBuilder $b) => $b->toggleQuery('debug', 1),
            'renameQuery' => static fn (UrlKitBuilder $b) => $b->renameQuery('page', 'p'),
            'appendPath' => static fn (UrlKitBuilder $b) => $b->appendPath('42'),
            'addPath' => static fn (UrlKitBuilder $b) => $b->addPath('42'),
            'prependPath' => static fn (UrlKitBuilder $b) => $b->prependPath('en'),
            'removePath' => static fn (UrlKitBuilder $b) => $b->removePath('v1'),
            'replacePath' => static fn (UrlKitBuilder $b) => $b->replacePath('v1', 'v2'),
            'normalizePath' => static fn (UrlKitBuilder $b) => $b->normalizePath(),
            'cleanPath' => static fn (UrlKitBuilder $b) => $b->cleanPath(),
            'trimPath' => static fn (UrlKitBuilder $b) => $b->trimPath(),
            'encodePath' => static fn (UrlKitBuilder $b) => $b->withPath('/a b')->encodePath(),
            'addLeadingSlash' => static fn (
                UrlKitBuilder $b,
            ) => $b->withScheme(null)->withHost(null)->withPath('a')->addLeadingSlash(),
            'removeLeadingSlash' => static fn (UrlKitBuilder $b) => $b->removeLeadingSlash(),
            'addTrailingSlash' => static fn (UrlKitBuilder $b) => $b->withPath('/x')->addTrailingSlash(),
            'removeTrailingSlash' => static fn (UrlKitBuilder $b) => $b->removeTrailingSlash(),
            'normalize' => static fn (UrlKitBuilder $b) => $b->normalize(),
            'canonicalize' => static fn (UrlKitBuilder $b) => $b->canonicalize(true),
            'lowercaseHost' => static fn (UrlKitBuilder $b) => $b->lowercaseHost(),
            'normalizeScheme' => static fn (UrlKitBuilder $b) => $b->normalizeScheme(),
            'removeDefaultPort' => static fn (UrlKitBuilder $b) => $b->removeDefaultPort(),
            'removeDuplicateSlashes' => static fn (UrlKitBuilder $b) => $b->removeDuplicateSlashes(),
            'removeDotSegments' => static fn (UrlKitBuilder $b) => $b->removeDotSegments(),
            'removeFragment' => static fn (UrlKitBuilder $b) => $b->removeFragment(),
            'removeEmptyQuery' => static fn (UrlKitBuilder $b) => $b->withQuery('')->removeEmptyQuery(),
            'removeEmptyParameters' => static fn (UrlKitBuilder $b) => $b->removeEmptyParameters(),
            'removeTrackingParameters' => static fn (UrlKitBuilder $b) => $b->removeTrackingParameters(),
            'removeWWW' => static fn (UrlKitBuilder $b) => $b->removeWWW(),
            'addWWW' => static fn (UrlKitBuilder $b) => $b->removeWWW()->addWWW(),
            'normalizeEncoding' => static fn (UrlKitBuilder $b) => $b->withPath('/%7euser')->normalizeEncoding(),
            'when' => static fn (UrlKitBuilder $b) => $b->when(
                true,
                static fn (UrlKitBuilder $u) => $u->setQuery('w', 1),
            ),
            'unless' => static fn (UrlKitBuilder $b) => $b->unless(
                false,
                static fn (UrlKitBuilder $u) => $u->setQuery('w', 1),
            ),
            'tap' => static fn (UrlKitBuilder $b) => $b->tap(
                static fn (UrlKitBuilder $u) => $u->setQuery('ignored', 1),
            ),
            'transform' => static fn (UrlKitBuilder $b) => $b->transform(
                static fn (UrlKitBuilder $u) => $u->setQuery('t', 1),
            ),
            'through' => static fn (UrlKitBuilder $b) => $b->through(
                static fn (UrlKitBuilder $u) => $u->setQuery('t', 1),
            ),
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transformationNames(): iterable
    {
        foreach (array_keys(self::transformations()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('transformationNames')]
    public function testTransformationDoesNotModifyTheOriginal(string $name): void
    {
        $original = UrlKitBuilder::make(self::ORIGINAL);
        $snapshot = $original->toArray();

        $result = self::transformations()[$name]($original);

        self::assertSame(self::ORIGINAL, $original->toString(), $name . ' modified the original.');
        self::assertSame($snapshot, $original->toArray());
        self::assertInstanceOf(UrlKitBuilder::class, $result);
    }

    #[DataProvider('transformationNames')]
    public function testChangingTransformationsReturnANewInstance(string $name): void
    {
        $original = UrlKitBuilder::make(self::ORIGINAL);
        $result = self::transformations()[$name]($original);

        if ($name === 'tap') {
            self::assertSame($original, $result, 'tap() returns the same builder by design.');

            return;
        }

        self::assertNotSame($original, $result);
        self::assertNotSame(self::ORIGINAL, $result->toString(), $name . ' should change the URL in this scenario.');
    }

    /**
     * Guard: a new builder method returning a builder must be added to transformations().
     */
    public function testEveryBuilderReturningMethodIsCovered(): void
    {
        $covered = array_keys(self::transformations());
        $missing = [];

        foreach ((new ReflectionClass(UrlKitBuilder::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            if (
                $method->isStatic()
                || !$type instanceof ReflectionNamedType
                || !in_array($type->getName(), ['self', UrlKitBuilder::class], true)
            ) {
                continue;
            }
            if (!in_array($method->getName(), $covered, true)) {
                $missing[] = $method->getName();
            }
        }

        self::assertSame([], $missing, 'Add these methods to ImmutabilityTest::transformations().');
    }

    public function testLongChainLeavesEveryIntermediateUntouched(): void
    {
        $a = UrlKitBuilder::make('https://example.com/');
        $b = $a->withPath('/products');
        $c = $b->setQuery('page', 2);
        $d = $c->withFragment('top');

        self::assertSame('https://example.com/', $a->toString());
        self::assertSame('https://example.com/products', $b->toString());
        self::assertSame('https://example.com/products?page=2', $c->toString());
        self::assertSame('https://example.com/products?page=2#top', $d->toString());
    }

    public function testBuilderIsReadonly(): void
    {
        self::assertTrue((new ReflectionClass(UrlKitBuilder::class))->isReadOnly());
    }
}
