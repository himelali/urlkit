<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Integrations\Native\NativeDNSResolver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * IP literals are returned without a lookup, so those tests are offline. The "localhost" test may
 * query the configured DNS server and is in the "network" group, excluded by default
 * (run it with: vendor/bin/phpunit --group network). Security tests use FakeDNSResolver.
 */
final class NativeDNSResolverTest extends TestCase
{
    public function testIpLiteralsAreReturnedWithoutLookup(): void
    {
        $resolver = new NativeDNSResolver();

        self::assertSame(['127.0.0.1'], $resolver->resolve('127.0.0.1'));
        self::assertSame(['2001:db8::1'], $resolver->resolve('[2001:DB8::0:1]'));
        self::assertSame(
            ['127.0.0.1'],
            $resolver->resolve('2130706433'),
            'Numeric aliases are decoded, not looked up.',
        );
    }

    public function testEmptyHost(): void
    {
        self::assertSame([], (new NativeDNSResolver())->resolve(''));
        self::assertSame([], (new NativeDNSResolver())->resolve('.'));
    }

    #[Group('network')]
    public function testLocalhostResolvesToLoopbackWithoutWarnings(): void
    {
        $addresses = (new NativeDNSResolver())->resolve('localhost');

        if ($addresses === []) {
            self::markTestSkipped('This environment does not resolve "localhost".');
        }

        foreach ($addresses as $address) {
            self::assertContains($address, ['127.0.0.1', '::1']);
        }
    }
}
