<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\ValueObjects\URLPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class URLPathTest extends TestCase
{
    public function testConstructorRejectsUnencodedCharacters(): void
    {
        $this->expectException(InvalidURLException::class);

        new URLPath('/a b');
    }

    public function testFromStringEncodes(): void
    {
        self::assertSame('/my%20file.pdf', URLPath::fromString('/my file.pdf')->value());
        self::assertSame('/a%20b', URLPath::fromString('/a%20b')->value());
    }

    public function testFromSegments(): void
    {
        self::assertSame('/a/b%2Fc/d%20e', URLPath::fromSegments(['a', 'b/c', 'd e'])->value());
        self::assertSame('a/1/', URLPath::fromSegments(['a', 1], false, true)->value());
        self::assertSame('/', URLPath::fromSegments([])->value());
        self::assertSame('', URLPath::fromSegments([], false)->value());
    }

    public function testSegments(): void
    {
        $path = new URLPath('/a//b%20c/d/');

        self::assertSame(['a', 'b c', 'd'], $path->segments());
        self::assertSame(['a', 'b%20c', 'd'], $path->rawSegments());
        self::assertSame(3, $path->depth());
        self::assertCount(3, $path);
        self::assertSame('a', $path->firstSegment());
        self::assertSame('d', $path->lastSegment());
    }

    public function testSegmentIsOneBasedAndSupportsNegativeIndexes(): void
    {
        $path = new URLPath('/users/42/posts');

        self::assertSame('users', $path->segment(1));
        self::assertSame('posts', $path->segment(3));
        self::assertSame('posts', $path->segment(-1));
        self::assertSame('users', $path->segment(-3));
        self::assertNull($path->segment(0));
        self::assertNull($path->segment(4));
        self::assertSame('x', $path->segment(-4, 'x'));
    }

    public function testEmptyPath(): void
    {
        $path = new URLPath('');

        self::assertTrue($path->isEmpty());
        self::assertSame([], $path->segments());
        self::assertNull($path->firstSegment());
        self::assertNull($path->lastSegment());
        self::assertNull($path->filename());
        self::assertSame('', $path->directory());
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, string}>
     */
    public static function files(): iterable
    {
        yield 'file with extension' => ['/a/b/report.pdf', 'report.pdf', 'pdf', '/a/b'];
        yield 'double extension' => ['/archive.tar.gz', 'archive.tar.gz', 'gz', '/'];
        yield 'dot file' => ['/.htaccess', '.htaccess', null, '/'];
        yield 'trailing dot' => ['/file.', 'file.', null, '/'];
        yield 'no extension' => ['/a/README', 'README', null, '/a'];
        yield 'directory' => ['/a/b/', null, null, '/a'];
        yield 'root' => ['/', null, null, '/'];
        yield 'relative file' => ['file.txt', 'file.txt', 'txt', ''];
        yield 'encoded name' => ['/docs/my%20file.PDF', 'my file.PDF', 'PDF', '/docs'];
    }

    #[DataProvider('files')]
    public function testFilenameExtensionAndDirectory(
        string $path,
        ?string $filename,
        ?string $extension,
        string $directory,
    ): void {
        $value = new URLPath($path);

        self::assertSame($filename, $value->filename());
        self::assertSame($extension, $value->extension());
        self::assertSame($directory, $value->directory());
    }

    public function testContainsStartsWithEndsWithUseDecodedPath(): void
    {
        $path = new URLPath('/api/v1/my%20docs');

        self::assertTrue($path->contains('my docs'));
        self::assertTrue($path->startsWith('/api'));
        self::assertTrue($path->endsWith('docs'));
        self::assertFalse($path->contains('v2'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function appends(): iterable
    {
        yield 'simple' => ['/api', 'users', '/api/users'];
        yield 'avoids double slash' => ['/api/', '/users', '/api/users'];
        yield 'keeps trailing slash of appended part' => ['/api', 'users/', '/api/users/'];
        yield 'onto root' => ['/', 'users', '/users'];
        yield 'onto empty' => ['', 'users', 'users'];
        yield 'encodes' => ['/files', 'my file.txt', '/files/my%20file.txt'];
        yield 'nothing' => ['/api', '', '/api'];
        yield 'just a slash' => ['/api', '/', '/api/'];
    }

    #[DataProvider('appends')]
    public function testAppend(string $base, string $append, string $expected): void
    {
        self::assertSame($expected, (new URLPath($base))->append($append)->value());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function prepends(): iterable
    {
        yield 'simple' => ['/users', 'api', '/api/users'];
        yield 'keeps trailing slash' => ['users/', '/api/', '/api/users/'];
        yield 'relative stays relative' => ['users', 'api', 'api/users'];
        yield 'onto root' => ['/', 'api', '/api'];
        yield 'onto empty' => ['', 'api/', 'api/'];
        yield 'nested prefix' => ['/x', '/api/v1', '/api/v1/x'];
        yield 'nothing' => ['/x', '', '/x'];
        yield 'just a slash' => ['x', '/', '/x'];
    }

    #[DataProvider('prepends')]
    public function testPrepend(string $base, string $prepend, string $expected): void
    {
        self::assertSame($expected, (new URLPath($base))->prepend($prepend)->value());
    }

    public function testSlashControl(): void
    {
        $path = new URLPath('a/b');

        self::assertSame('/a/b', $path->withLeadingSlash()->value());
        self::assertSame('a/b/', $path->withTrailingSlash()->value());
        self::assertSame('a/b', (new URLPath('///a/b'))->withoutLeadingSlash()->value());
        self::assertSame('/a/b', (new URLPath('/a/b//'))->withoutTrailingSlash()->value());
        self::assertSame('', (new URLPath('/'))->withoutTrailingSlash()->value());
        self::assertTrue((new URLPath('/a/'))->hasLeadingSlash());
        self::assertTrue((new URLPath('/a/'))->hasTrailingSlash());
        self::assertFalse($path->isAbsolute());
    }

    public function testWithoutDuplicateSlashes(): void
    {
        self::assertSame('/a/b/c/', (new URLPath('//a//b///c//'))->withoutDuplicateSlashes()->value());
    }

    /**
     * Examples from RFC 3986 section 5.2.4 and 5.4.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function dotSegments(): iterable
    {
        yield 'rfc example 1' => ['/a/b/c/./../../g', '/a/g'];
        yield 'rfc example 2' => ['mid/content=5/../6', 'mid/6'];
        yield 'single dot' => ['/a/./b', '/a/b'];
        yield 'double dot' => ['/a/b/../c', '/a/c'];
        yield 'above root' => ['/../../a', '/a'];
        yield 'trailing dot' => ['/a/b/.', '/a/b/'];
        yield 'trailing double dot' => ['/a/b/..', '/a/'];
        yield 'only dots' => ['..', ''];
        yield 'relative dots' => ['../a/./b', 'a/b'];
        yield 'dots inside names are kept' => ['/a/.b/..c/d.', '/a/.b/..c/d.'];
        yield 'no dots' => ['/a/b', '/a/b'];
    }

    #[DataProvider('dotSegments')]
    public function testWithoutDotSegments(string $path, string $expected): void
    {
        self::assertSame($expected, (new URLPath($path))->withoutDotSegments()->value());
    }

    public function testNormalizedEncodingAndDecoding(): void
    {
        $path = new URLPath('/%7euser/a%2fb/%c3%a9');

        self::assertSame('/~user/a%2Fb/%C3%A9', $path->withNormalizedEncoding()->value());
        self::assertSame('/~user/a%2fb/é', $path->decoded());
    }

    public function testImmutabilityAndEquality(): void
    {
        $path = new URLPath('/a');
        $path->append('b');
        $path->withTrailingSlash();

        self::assertSame('/a', (string) $path);
        self::assertTrue($path->equals(new URLPath('/a')));
        self::assertFalse($path->equals(new URLPath('/a/')));
        self::assertSame('"\/a"', json_encode($path));
    }
}
