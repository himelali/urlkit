<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Tests\Support\Sort;
use Himelali\URLKit\ValueObjects\URLQuery;
use PHPUnit\Framework\TestCase;

final class URLQueryTest extends TestCase
{
    public function testParsesQueryString(): void
    {
        $query = URLQuery::fromString('a=1&b=two+words&c=%26&flag&empty=');

        self::assertSame([['a', '1'], ['b', 'two words'], ['c', '&'], ['flag', null], ['empty', '']], $query->pairs());
        self::assertSame(['a' => '1', 'b' => 'two words', 'c' => '&', 'flag' => '', 'empty' => ''], $query->toArray());
    }

    public function testSkipsEmptySegmentsAndKeepsALeadingQuestionMark(): void
    {
        self::assertSame(['a' => '1', 'b' => '2'], URLQuery::fromString('a=1&&b=2&')->toArray());
        self::assertSame(
            ['?a' => '1'],
            URLQuery::fromString('?a=1')->toArray(),
            'The query component of "http://x/??a=1" is "?a=1".',
        );
        self::assertTrue(URLQuery::fromString(null)->isEmpty());
        self::assertTrue(URLQuery::fromString('')->isEmpty());
        self::assertSame([['?', null]], URLQuery::fromString('?')->pairs());
    }

    public function testRejectsInvalidQuery(): void
    {
        $this->expectException(InvalidURLException::class);

        URLQuery::fromString('a=1 2');
    }

    public function testRepeatedKeysArePreserved(): void
    {
        $query = URLQuery::fromString('a=1&a=2&a=3');

        self::assertSame('a=1&a=2&a=3', $query->toString());
        self::assertSame(['1', '2', '3'], $query->all('a'));
        self::assertSame('3', $query->get('a'), 'Last value wins in array form, like $_GET.');
        self::assertCount(1, $query);
    }

    public function testNestedParameters(): void
    {
        $query = URLQuery::fromString('filter%5Bcolor%5D=red&filter[size][]=s&filter[size][]=m&tags[]=a&tags[]=b');

        self::assertSame([
            'filter' => ['color' => 'red', 'size' => ['s', 'm']],
            'tags' => ['a', 'b'],
        ], $query->toArray());
        self::assertSame('red', $query->get('filter[color]'));
        self::assertSame(['s', 'm'], $query->get('filter[size]'));
        self::assertSame('m', $query->get('filter[size][1]'));
        self::assertSame('none', $query->get('filter[missing]', 'none'));
        self::assertSame('none', $query->get('filter[color][deeper]', 'none'));
    }

    public function testKeysAreNotMangledLikeParseStr(): void
    {
        $query = URLQuery::fromString('user.name=a&first+name=b');

        self::assertSame(['user.name' => 'a', 'first name' => 'b'], $query->toArray());
    }

    public function testDeeplyNestedKeysDoNotExhaustPcre(): void
    {
        $key = 'a' . str_repeat('[x]', 20000);
        $query = URLQuery::fromString(rawurlencode($key) . '=1');

        $value = $query->toArray()['a'];
        $depth = 0;
        while (is_array($value)) {
            $value = $value['x'] ?? null;
            $depth++;
        }

        self::assertSame(20000, $depth);
        self::assertSame('1', $value);
    }

    public function testMalformedBracketKeysAreLiteral(): void
    {
        self::assertSame(
            ['a[b' => '1', '[x]' => '2', 'c]' => '3'],
            URLQuery::fromString('a[b=1&[x]=2&c]=3')->toArray(),
        );
    }

    public function testFromArraySerialization(): void
    {
        $query = URLQuery::fromArray([
            'page' => 2,
            'q' => 'a&b c',
            'active' => true,
            'deleted' => false,
            'flag' => null,
            'price' => 9.5,
            'sort' => Sort::Latest,
            'ids' => [1, 2],
            'none' => [],
        ]);

        self::assertSame(
            'page=2&q=a%26b%20c&active=1&deleted=0&flag&price=9.5&sort=latest&ids%5B0%5D=1&ids%5B1%5D=2',
            $query->toString(),
        );
        self::assertSame(['1', '2'], $query->get('ids'));
    }

    public function testFromArrayRejectsUnsupportedValues(): void
    {
        $this->expectException(URLException::class);

        URLQuery::fromArray(['a' => new \stdClass()]);
    }

    public function testFromArrayRejectsNonFiniteFloats(): void
    {
        $this->expectException(URLException::class);

        URLQuery::fromArray(['a' => INF]);
    }

    public function testFromArrayRejectsEmptyNames(): void
    {
        $this->expectException(URLException::class);

        URLQuery::fromArray(['' => 'x']);
    }

    public function testAddAppends(): void
    {
        $query = URLQuery::fromString('page=1');

        self::assertSame('page=1&page=2', $query->add('page', 2)->toString());
        self::assertSame('page=1&a=1&b=2', $query->add(['a' => 1, 'b' => 2])->toString());
        self::assertSame('page=1&flag', $query->add('flag')->toString());
    }

    public function testSetReplacesAllOccurrencesAtFirstPosition(): void
    {
        $query = URLQuery::fromString('a=1&page=1&b=2&page=5');

        self::assertSame('a=1&page=2&b=2', $query->set('page', 2)->toString());
        self::assertSame('a=1&page=1&b=2&page=5&new=x', $query->set('new', 'x')->toString());
        self::assertSame('a=9&page=1&b=8&page=5', $query->set(['a' => 9, 'b' => 8])->toString());
    }

    public function testSetReplacesBracketForms(): void
    {
        $query = URLQuery::fromString('filter[a]=1&x=1&filter[b]=2');

        self::assertSame('filter%5Bc%5D=3&x=1', $query->set('filter', ['c' => 3])->toString());
        self::assertSame('x=1', $query->set('filter', [])->toString());
    }

    public function testUpdateOnlyTouchesExistingKeys(): void
    {
        $query = URLQuery::fromString('page=1&sort=asc');

        self::assertSame('page=2&sort=asc', $query->update(['page' => 2, 'missing' => 1])->toString());
        self::assertSame('page=1&sort=asc', $query->update('missing', 1)->toString());
    }

    public function testMergeIsRecursive(): void
    {
        $query = URLQuery::fromString('filter[color]=red&filter[size]=s&page=1');

        $merged = $query->merge(['filter' => ['size' => 'm', 'brand' => 'x'], 'page' => 2, 'new' => 'y']);

        self::assertSame([
            'filter' => ['color' => 'red', 'size' => 'm', 'brand' => 'x'],
            'page' => '2',
            'new' => 'y',
        ], $merged->toArray());
    }

    public function testReplace(): void
    {
        self::assertSame('b=2', URLQuery::fromString('a=1')->replace(['b' => 2])->toString());
    }

    public function testRemoveOnlyAndExcept(): void
    {
        $query = URLQuery::fromString('a=1&b=2&c[x]=3&cc=4');

        self::assertSame('a=1&b=2&cc=4', $query->remove('c')->toString());
        self::assertSame('cc=4', $query->remove(['a', 'b', 'c'])->toString());
        self::assertSame('a=1&c[x]=3', $query->only(['a', 'c'])->toString());
        self::assertSame('b=2&cc=4', $query->except(['a', 'c'])->toString());
    }

    public function testHas(): void
    {
        $query = URLQuery::fromString('a=1&filter[x]=2&flag');

        self::assertTrue($query->has('a'));
        self::assertTrue($query->has('filter'));
        self::assertTrue($query->has('filter[x]'));
        self::assertTrue($query->has('flag'));
        self::assertFalse($query->has('fil'));
        self::assertFalse($query->has('b'));
    }

    public function testKeysValuesAndCount(): void
    {
        $query = URLQuery::fromString('a=1&b=2&tags[]=x&tags[]=y&0=zero');

        self::assertSame(['a', 'b', 'tags', '0'], $query->keys());
        self::assertSame(['1', '2', ['x', 'y'], 'zero'], $query->values());
        self::assertSame(4, $query->count());
    }

    public function testFilter(): void
    {
        $query = URLQuery::fromString('a=1&b=&c=3');

        self::assertSame('a=1&c=3', $query->filter(static fn (mixed $value): bool => $value !== '')->toString());
        self::assertSame(
            'c=3',
            $query->filter(static fn (mixed $value, string $key): bool => $key === 'c')->toString(),
        );
    }

    public function testSortIsStable(): void
    {
        $query = URLQuery::fromString('b=1&a=2&b=0&A=3');

        self::assertSame('A=3&a=2&b=1&b=0', $query->sort()->toString());
        self::assertSame(
            'b=1&b=0&a=2&A=3',
            $query->sort(static fn (string $x, string $y): int => strcasecmp($y, $x))->toString(),
        );
    }

    public function testRename(): void
    {
        $query = URLQuery::fromString('q=x&filter[a]=1&other=2');

        self::assertSame('search=x&filter[a]=1&other=2', $query->rename('q', 'search')->toString());
        self::assertSame('q=x&f%5Ba%5D=1&other=2', $query->rename('filter', 'f')->toString());
    }

    public function testRenameRejectsEmptyTarget(): void
    {
        $this->expectException(URLException::class);

        URLQuery::fromString('a=1')->rename('a', '');
    }

    public function testToggle(): void
    {
        $query = URLQuery::fromString('a=1&debug=1');

        self::assertSame('a=1', $query->toggle('debug')->toString());
        self::assertSame('a=1&debug=1&preview=yes', $query->toggle('preview', 'yes')->toString());
    }

    public function testWithoutEmptyValues(): void
    {
        self::assertSame('a=1&d=0', URLQuery::fromString('a=1&b=&c&d=0')->withoutEmptyValues()->toString());
    }

    public function testUnmodifiedPairsKeepTheirOriginalEncoding(): void
    {
        $query = URLQuery::fromString('q=caf%c3%a9&tags[]=a,b&x=1');

        self::assertSame('q=caf%c3%a9&tags[]=a,b&x=2', $query->set('x', 2)->toString());
    }

    public function testImmutability(): void
    {
        $query = URLQuery::fromString('a=1');

        $query->add('b', 2);
        $query->set('a', 3);
        $query->remove('a');
        $query->sort();

        self::assertSame('a=1', $query->toString());
    }

    public function testEqualsIsOrderSensitive(): void
    {
        self::assertTrue(URLQuery::fromString('a=1&b=2')->equals(URLQuery::fromArray(['a' => 1, 'b' => 2])));
        self::assertFalse(URLQuery::fromString('a=1&b=2')->equals(URLQuery::fromString('b=2&a=1')));
    }

    public function testIterationAndJson(): void
    {
        $query = URLQuery::fromString('a=1&b[]=2');

        self::assertSame(['a' => '1', 'b' => ['2']], iterator_to_array($query));
        self::assertSame('{"a":"1","b":["2"]}', json_encode($query));
        self::assertSame('a=1&b[]=2', (string) $query);
    }

    public function testEncodedDelimitersInValuesRoundTrip(): void
    {
        $query = URLQuery::fromArray(['redirect' => 'https://example.com/?a=1&b=2#x']);

        self::assertSame('https://example.com/?a=1&b=2#x', URLQuery::fromString($query->toString())->get('redirect'));
    }
}
