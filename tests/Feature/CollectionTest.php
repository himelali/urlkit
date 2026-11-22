<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Feature;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\ExtractionManager;
use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
use Himelali\URLKit\UrlKitCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    // ---------------------------------------------------------------- extraction

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'sentence' => ['Visit https://example.com/docs today.', ['https://example.com/docs']];
        yield 'trailing punctuation' => [
            'See https://example.com/a, https://example.com/b; and https://example.com/c!',
            ['https://example.com/a', 'https://example.com/b', 'https://example.com/c'],
        ];
        yield 'parentheses around' => ['(see https://example.com/a)', ['https://example.com/a']];
        yield 'balanced parentheses kept' => [
            'Read https://en.wikipedia.org/wiki/Foo_(bar).',
            ['https://en.wikipedia.org/wiki/Foo_(bar)'],
        ];
        yield 'brackets' => ['[https://example.com/x]', ['https://example.com/x']];
        yield 'quotes' => [
            '"https://example.com/q" and \'https://example.com/s\'',
            ['https://example.com/q', 'https://example.com/s'],
        ];
        yield 'html' => ['<a href="https://example.com/x">link</a>', ['https://example.com/x']];
        yield 'query and fragment' => [
            'Go to https://example.com/s?q=a&b=c#top.',
            ['https://example.com/s?q=a&b=c#top'],
        ];
        yield 'multiline' => [
            "first http://a.example.com\nsecond https://b.example.com/",
            ['http://a.example.com', 'https://b.example.com/'],
        ];
        yield 'unicode text around' => ['দেখুন https://example.com/বাংলা এখানে', ['https://example.com/বাংলা']];
        yield 'other schemes ignored' => [
            'ftp://files.example.com and javascript://x and https://ok.example.com',
            ['https://ok.example.com'],
        ];
        yield 'invalid candidates skipped' => [
            'bad https://exa%zzmple.com and good https://good.example.com',
            ['https://good.example.com'],
        ];
        yield 'no scheme no match' => ['www.example.com and example.com', []];
        yield 'scheme glued to word is not split' => ['xhttps://example.com', ['xhttps://example.com']];
        yield 'nothing' => ['plain text', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testExtractAll(string $text, array $expected): void
    {
        $schemes = $text === 'xhttps://example.com' ? ['xhttps'] : ['http', 'https'];

        self::assertSame($expected, UrlKit::extractAll($text, $schemes));
        self::assertSame($expected[0] ?? null, UrlKit::extractFirst($text, $schemes));
    }

    public function testExtractWithOtherSchemes(): void
    {
        self::assertSame(
            ['ftp://files.example.com/a'],
            UrlKit::extractAll('get ftp://files.example.com/a now', ['ftp']),
        );
        self::assertSame(
            ['ftp://f.example.com', 'https://w.example.com'],
            UrlKit::extractAll('ftp://f.example.com https://w.example.com', ['*']),
        );
    }

    public function testExtractEmails(): void
    {
        $text = 'Contact john.doe+news@example.com or support@example.co.uk.'
            . ' Not https://user@evil.com/x, nor a@b, but mailto:hi@example.org.';

        self::assertSame(
            ['john.doe+news@example.com', 'support@example.co.uk', 'hi@example.org'],
            UrlKit::extractEmails($text),
        );
        self::assertSame(
            ['a@example.com'],
            UrlKit::extractEmails('a@example.com a@example.com'),
            'Duplicates removed.',
        );
    }

    public function testExtractDomains(): void
    {
        $text = 'https://www.example.com/a https://shop.example.com https://user.github.io'
            . ' http://127.0.0.1:8000 https://example.org';

        self::assertSame(['example.com', 'user.github.io', '127.0.0.1', 'example.org'], UrlKit::extractDomains($text));
    }

    public function testReplaceAndRemove(): void
    {
        $text = 'Docs: https://example.com/docs. Blog (https://example.com/blog).';

        self::assertSame(
            'Docs: <a href="https://example.com/docs">https://example.com/docs</a>.'
            . ' Blog (<a href="https://example.com/blog">https://example.com/blog</a>).',
            UrlKit::replaceURLs(
                $text,
                static fn (
                    string $url,
                ): string => '<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a>',
            ),
        );
        self::assertSame('Docs: [link]. Blog ([link]).', UrlKit::replaceURLs($text, '[link]'));
        self::assertSame('Docs: . Blog ().', UrlKit::removeURLs($text));
        self::assertSame('Docs: ~. Blog (~).', UrlKit::removeURLs($text, '~'));
        self::assertSame('no urls', UrlKit::removeURLs('no urls'));
    }

    public function testExtractionHandlesInvalidUtf8(): void
    {
        self::assertSame(
            ['https://example.com/x'],
            (new ExtractionManager())->extractAll("\xC3\x28 https://example.com/x"),
        );
    }

    // ---------------------------------------------------------------- collection

    public function testExtractReturnsACollection(): void
    {
        $urls = UrlKit::extract('https://b.example.com/2 https://a.example.com/1 https://A.example.com/1/');

        self::assertInstanceOf(UrlKitCollection::class, $urls);
        self::assertCount(3, $urls);
        self::assertSame('https://b.example.com/2', $urls->first()?->toString());
        self::assertSame('https://A.example.com/1/', $urls->last()?->toString());
    }

    public function testCollectionOperationsAreImmutable(): void
    {
        $original = UrlKit::collect(['https://b.com/x', 'https://a.com/y', 'https://B.com/x']);

        $sorted = $original->sort();
        $unique = $original->unique();
        $mapped = $original->map(static fn (UrlKitBuilder $url): UrlKitBuilder => $url->setQuery('ref', 1));
        $filtered = $original->filter(static fn (UrlKitBuilder $url): bool => $url->host() === 'a.com');

        self::assertSame(['https://b.com/x', 'https://a.com/y', 'https://B.com/x'], $original->toArray());
        self::assertSame(['https://B.com/x', 'https://a.com/y', 'https://b.com/x'], $sorted->toArray());
        self::assertSame(
            ['https://b.com/x', 'https://a.com/y'],
            $unique->toArray(),
            'Normalized duplicates removed, first kept.',
        );
        self::assertSame(
            ['https://b.com/x', 'https://a.com/y', 'https://B.com/x'],
            $original->unique(normalized: false)->toArray(),
        );
        self::assertSame(
            ['https://b.com/x?ref=1', 'https://a.com/y?ref=1', 'https://B.com/x?ref=1'],
            $mapped->toArray(),
        );
        self::assertSame(['https://a.com/y'], $filtered->toArray());
    }

    public function testMapReceivesIndexAndAcceptsStrings(): void
    {
        $mapped = UrlKit::collect(['https://a.com/', 'https://b.com/'])->map(
            static fn (UrlKitBuilder $url, int $i): string => $url->toString() . 'item' . $i,
        );

        self::assertSame(['https://a.com/item0', 'https://b.com/item1'], $mapped->toArray());
    }

    public function testDefaultFilterKeepsValidAbsoluteUrls(): void
    {
        $urls = UrlKit::collect(['https://ok.com', '/relative', 'mailto:a@b.com']);

        self::assertSame(['https://ok.com', 'mailto:a@b.com'], $urls->filter()->toArray());
        self::assertSame(['https://ok.com'], $urls->valid(['https'])->toArray());
        self::assertSame(['/relative', 'mailto:a@b.com'], $urls->invalid(['https'])->toArray());
        self::assertFalse($urls->validateAll());
        self::assertTrue($urls->filter()->validateAll());
        self::assertTrue(UrlKit::collect()->validateAll(), 'Empty collections are valid.');
    }

    public function testGroupByDomainAndDomains(): void
    {
        $urls = UrlKit::collect([
            'https://www.example.com/a',
            'https://shop.example.com/b',
            'https://example.org/',
            'http://10.0.0.1/',
            '/relative',
        ]);

        $groups = $urls->groupByDomain();

        self::assertSame(['example.com', 'example.org', '10.0.0.1', ''], array_keys($groups));
        self::assertSame(
            ['https://www.example.com/a', 'https://shop.example.com/b'],
            $groups['example.com']->toArray(),
        );
        self::assertSame(['/relative'], $groups['']->toArray());
        self::assertSame(['example.com', 'example.org', '10.0.0.1', ''], $urls->domains());
    }

    public function testNormalizeAllAndCustomSort(): void
    {
        $urls = UrlKit::collect(['HTTPS://B.com:443/x', 'https://a.com']);

        self::assertSame(['https://b.com/x', 'https://a.com/'], $urls->normalizeAll()->toArray());
        self::assertSame(
            ['https://a.com', 'HTTPS://B.com:443/x'],
            $urls->sort(
                static fn (UrlKitBuilder $a, UrlKitBuilder $b): int => strcmp(
                    (string) $a->hostname(),
                    (string) $b->hostname(),
                ),
            )->toArray(),
        );
    }

    public function testMergeIterationAndSerialization(): void
    {
        $a = UrlKit::collect(['https://a.com']);
        $merged = $a->merge(['https://b.com'])->merge(UrlKit::collect(['https://c.com']));

        self::assertSame(['https://a.com', 'https://b.com', 'https://c.com'], $merged->toArray());
        self::assertSame(['https://a.com'], $a->toArray());
        self::assertSame('["https:\/\/a.com","https:\/\/b.com","https:\/\/c.com"]', json_encode($merged));
        self::assertContainsOnlyInstancesOf(UrlKitBuilder::class, $merged->all());
        self::assertSame(
            ['https://a.com', 'https://b.com', 'https://c.com'],
            array_map(static fn (UrlKitBuilder $u): string => $u->toString(), iterator_to_array($merged)),
        );
        self::assertTrue(UrlKit::collect()->isEmpty());
        self::assertNull(UrlKit::collect()->first());
        self::assertNull(UrlKit::collect()->last());
        self::assertFalse($merged->isEmpty());
    }

    public function testMakeRejectsInvalidUrls(): void
    {
        $this->expectException(InvalidURLException::class);

        UrlKitCollection::make(['https://ok.com', 'https://exa mple.com']);
    }

    public function testValidateAllAndNormalizeAllOnTheFacade(): void
    {
        self::assertSame(
            ['home' => true, 'bad' => false, 0 => false],
            UrlKit::validateAll(['home' => 'https://example.com', 'bad' => 'not a url', '/relative']),
        );
        self::assertSame(
            ['a' => 'https://example.com/', 'b' => 'http://x.com/a'],
            UrlKit::normalizeAll(['a' => 'HTTPS://Example.com', 'b' => 'http://X.com:80/a']),
        );
    }

    public function testNormalizeAllThrowsOnInvalidInput(): void
    {
        $this->expectException(InvalidURLException::class);

        UrlKit::normalizeAll(['https://ok.com', 'https://exa mple.com']);
    }
}
