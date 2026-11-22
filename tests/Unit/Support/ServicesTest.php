<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Support;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Support\Config;
use Himelali\URLKit\Support\Services;
use PHPUnit\Framework\TestCase;

final class ServicesTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = new Config();
        $services = Services::create();

        self::assertSame(Normalizer::DEFAULT_TRACKING_PARAMETERS, $config->trackingParameters);
        self::assertNull($config->publicSuffixList);
        self::assertInstanceOf(NativeURLResolver::class, $services->resolver);
        self::assertSame(Normalizer::DEFAULT_TRACKING_PARAMETERS, $services->normalizer->trackingParameters());
    }

    public function testConfigIsApplied(): void
    {
        $services = Services::create(new Config(trackingParameters: ['ref']));

        self::assertSame(['ref'], $services->normalizer->trackingParameters());
    }

    public function testCustomPublicSuffixListIsUsedLazily(): void
    {
        $services = Services::create(new Config(publicSuffixList: __DIR__ . '/missing.dat'));

        $this->expectException(URLException::class);
        $services->domains->extractDomain('www.example.com');
    }

    public function testWithResolverReplacesOnlyTheResolver(): void
    {
        $services = Services::create();
        $resolver = new NativeURLResolver([], root: 'https://example.com');
        $changed = $services->withResolver($resolver);

        self::assertNotSame($services, $changed);
        self::assertSame($resolver, $changed->resolver);
        self::assertNotSame($resolver, $services->resolver);
        self::assertSame($services->encoder, $changed->encoder);
        self::assertSame($services->builder, $changed->builder);
        self::assertSame($services->normalizer, $changed->normalizer);
        self::assertSame($services->validator, $changed->validator);
        self::assertSame($services->queries, $changed->queries);
        self::assertSame($services->paths, $changed->paths);
        self::assertSame($services->domains, $changed->domains);
        self::assertSame($services->comparison, $changed->comparison);
        self::assertSame($services->network, $changed->network);
        self::assertSame($services->extraction, $changed->extraction);
    }

    public function testRequireRoot(): void
    {
        self::assertSame(
            'https://example.com/app',
            Services::create(resolver: new NativeURLResolver([], root: 'https://example.com/app'))->requireRoot(),
        );

        $this->expectException(URLException::class);
        Services::create(resolver: new NativeURLResolver([]))->requireRoot();
    }
}
