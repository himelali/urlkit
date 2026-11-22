<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\PathManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathManagerTest extends TestCase
{
    private PathManager $paths;

    protected function setUp(): void
    {
        $this->paths = new PathManager();
    }

    public function testAppendAndPrependKeepQueryAndFragment(): void
    {
        $p = $this->paths;

        self::assertSame(
            'https://x.com/api/users/42?a=1#f',
            $p->appendPath('https://x.com/api?a=1#f', 'users', '42')->toString(),
        );
        self::assertSame('https://x.com/api/users', $p->addPath('https://x.com/api/', '/users')->toString());
        self::assertSame('https://x.com/v1/users?a=1', $p->prependPath('https://x.com/users?a=1', 'v1')->toString());
        self::assertSame('https://x.com/docs', $p->appendPath('https://x.com', 'docs')->toString());
    }

    /**
     * @return iterable<string, array{string, string|int, string}>
     */
    public static function removals(): iterable
    {
        yield 'segment' => ['https://x.com/api/v1/users', 'v1', 'https://x.com/api/users'];
        yield 'every occurrence' => ['/a/x/b/x', 'x', '/a/b'];
        yield 'sequence' => ['/api/v1/users/v1', 'api/v1', '/users/v1'];
        yield 'whole segments only' => ['/api/v10/users', 'v1', '/api/v10/users'];
        yield 'decoded match' => ['/a/my%20docs/b', 'my docs', '/a/b'];
        yield 'keeps trailing slash' => ['/a/b/', 'b', '/a/'];
        yield 'last segment leaves root' => ['https://x.com/a', 'a', 'https://x.com/'];
        yield 'missing' => ['/a/b', 'z', '/a/b'];
        yield 'empty search' => ['/a/b', '', '/a/b'];
        yield 'by position' => ['/a/b/c', 2, '/a/c'];
        yield 'by negative position' => ['/a/b/c', -1, '/a/b'];
        yield 'position out of range' => ['/a/b/c', 9, '/a/b/c'];
        yield 'position zero' => ['/a/b/c', 0, '/a/b/c'];
    }

    #[DataProvider('removals')]
    public function testRemovePath(string $url, string|int $segment, string $expected): void
    {
        self::assertSame($expected, $this->paths->removePath($url, $segment)->toString());
    }

    public function testReplacePath(): void
    {
        $p = $this->paths;

        self::assertSame(
            'https://x.com/api/v2/users',
            $p->replacePath('https://x.com/api/v1/users', 'v1', 'v2')->toString(),
        );
        self::assertSame('/new/path/users', $p->replacePath('/api/v1/users', 'api/v1', 'new/path')->toString());
        self::assertSame('/a/my%20file', $p->replacePath('/a/b', 'b', 'my file')->toString());
        self::assertSame('/users', $p->replacePath('/api/users', 'api', '')->toString());
    }

    public function testNormalizeCleanAndTrim(): void
    {
        $p = $this->paths;

        self::assertSame('https://x.com/a//c/', $p->normalizePath('https://x.com/a/./b/..//%63/')->toString());
        self::assertSame('https://x.com/a/c', $p->cleanPath('https://x.com//a/./b/..//c/')->toString());
        self::assertSame('https://x.com/', $p->cleanPath('https://x.com//')->toString());
        self::assertSame('https://x.com/a/b', $p->trimPath('https://x.com/a/b/')->toString());
        self::assertSame('a/b', $p->trimPath('/a/b/')->toString());
    }

    public function testReading(): void
    {
        $p = $this->paths;
        $url = 'https://x.com/api/v1/my%20file.txt?q=1';

        self::assertSame(['api', 'v1', 'my file.txt'], $p->segments($url));
        self::assertSame('v1', $p->segment($url, 2));
        self::assertSame('my file.txt', $p->segment($url, -1));
        self::assertSame(3, $p->depth($url));
        self::assertTrue($p->contains($url, 'v1/my file'));
        self::assertTrue($p->startsWith($url, '/api'));
        self::assertTrue($p->endsWith($url, '.txt'));
        self::assertSame('/api/v1/my file.txt', $p->decodePath($url));
        self::assertSame('/api/v1/my%20file.txt', $p->toPath($url)->value());
    }

    public function testSlashes(): void
    {
        $p = $this->paths;

        self::assertSame('https://x.com/a/', $p->addTrailingSlash('https://x.com/a')->toString());
        self::assertSame('https://x.com/a', $p->removeTrailingSlash('https://x.com/a/')->toString());
        self::assertSame('/a', $p->addLeadingSlash('a')->toString());
        self::assertSame('a', $p->removeLeadingSlash('/a')->toString());
        self::assertSame(
            'https://x.com/a',
            $p->removeLeadingSlash('https://x.com/a')->toString(),
            'A URL with a host keeps its leading slash.',
        );
    }

    public function testDotSegmentsAndEncoding(): void
    {
        $p = $this->paths;

        self::assertSame('https://x.com/my%20file%E2%9C%93', $p->encodePath('https://x.com/my%20file✓')->toString());
    }

    public function testInvalidUrlThrows(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->paths->appendPath('https://x.com/a b', 'c');
    }
}
