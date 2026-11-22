<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Network;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Network\ConnectionTarget;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Support\OptionReader;
use Himelali\URLKit\Tests\Support\FakeDNSResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetworkValueObjectsTest extends TestCase
{
    public function testConnectionTarget(): void
    {
        $target = new ConnectionTarget(
            'https://example.com/a',
            'example.com',
            443,
            ['93.184.216.34', '2606:2800:220:1::248'],
        );

        self::assertSame(
            ['example.com:443:93.184.216.34', 'example.com:443:[2606:2800:220:1::248]'],
            $target->curlResolveEntries(),
        );
        self::assertTrue($target->allows('93.184.216.34'));
        self::assertTrue($target->allows('2606:2800:220:1::248'));
        self::assertFalse($target->allows('127.0.0.1'));
    }

    public function testSecurityManagerBuildsConnectionTargets(): void
    {
        $security = new SecurityManager(
            SecurityPolicy::forOutboundRequests(),
            new FakeDNSResolver(['xn--bcher-kva.de' => ['93.184.216.34']]),
        );

        $target = $security->connectionTarget($security->checkResolved('https://Bücher.de/path?q=1#frag'));

        self::assertNotNull($target);
        self::assertSame(
            'https://xn--bcher-kva.de/path?q=1',
            $target->url,
            'The URL uses exactly the pinned name; the fragment is never sent.',
        );
        self::assertSame('xn--bcher-kva.de', $target->host, 'Pinning uses the ASCII host.');
        self::assertSame(443, $target->port);
        self::assertSame(['93.184.216.34'], $target->addresses);

        self::assertNull(
            $security->connectionTarget($security->check('https://example.com/')),
            'No addresses without DNS resolution.',
        );
        self::assertNull(
            $security->connectionTarget($security->checkResolved('http://localhost/')),
            'Unsafe results have no target.',
        );
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function webUrls(): iterable
    {
        yield 'https' => ['https://example.com/a?b', 'https://example.com/a?b'];
        yield 'http' => ['http://example.com', 'http://example.com'];
        yield 'empty host' => ['https:///x', null];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'relative' => ['/a', null];
        yield 'protocol relative' => ['//example.com', null];
        yield 'malformed' => ['https://exa mple.com', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'array' => [['https://example.com'], null];
    }

    #[DataProvider('webUrls')]
    public function testWebURL(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, NativeURLResolver::webURL($value));
    }

    public function testOptionReader(): void
    {
        $read = new OptionReader([
            's' => 'x', 'empty' => '', 'b' => true, 'i' => '42', 'neg' => -3, 'f' => '1.5', 'fi' => 2,
            'a' => ['k' => 'v'], 'csv' => ' a, b ,,c ', 'list' => ['x', 'y'], 'ints' => [1, 2], 'map' => ['k' => 'v'],
        ], 'test', ['s', 'empty', 'b', 'i', 'neg', 'f', 'fi', 'a', 'csv', 'list', 'ints', 'map', 'missing']);

        self::assertSame('x', $read->string('s'));
        self::assertNull($read->string('empty'), 'Empty strings are unset (unset environment variables).');
        self::assertNull($read->string('missing'));
        self::assertTrue($read->bool('b'));
        self::assertSame(42, $read->int('i'));
        self::assertSame(-3, $read->int('neg'));
        self::assertSame(1.5, $read->float('f'));
        self::assertSame(2.0, $read->float('fi'));
        self::assertSame(['k' => 'v'], $read->array('a'));
        self::assertSame(['a', 'b', 'c'], $read->stringList('csv'));
        self::assertSame(['x', 'y'], $read->stringList('list'));
        self::assertSame([1, 2], $read->intList('ints'));
        self::assertSame(['k' => 'v'], $read->stringMap('map'));
        self::assertNull($read->intList('missing'));
        self::assertNull($read->stringMap('missing'));
    }

    public function testOptionReaderRejectsUnknownKeys(): void
    {
        $this->expectException(URLException::class);
        $this->expectExceptionMessage('Unknown test option(s): typo');

        new OptionReader(['typo' => 1], 'test', ['known']);
    }
}
