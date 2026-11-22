<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Managers\QueryManager;
use Himelali\URLKit\ValueObjects\URLComponents;
use PHPUnit\Framework\TestCase;

final class QueryManagerTest extends TestCase
{
    private const URL = 'https://example.com/products?page=1&sort=latest&tags[]=a&tags[]=b#list';

    private QueryManager $queries;

    protected function setUp(): void
    {
        $this->queries = new QueryManager();
    }

    public function testReading(): void
    {
        $q = $this->queries;

        self::assertSame('1', $q->get(self::URL, 'page'));
        self::assertSame('b', $q->get(self::URL, 'tags[1]'));
        self::assertSame('none', $q->get(self::URL, 'missing', 'none'));
        self::assertSame(['page' => '1', 'sort' => 'latest', 'tags' => ['a', 'b']], $q->all(self::URL));
        self::assertTrue($q->has(self::URL, 'tags'));
        self::assertFalse($q->has(self::URL, 'tag'));
        self::assertSame(3, $q->count(self::URL));
        self::assertSame(['page', 'sort', 'tags'], $q->keys(self::URL));
        self::assertSame(['1', 'latest', ['a', 'b']], $q->values(self::URL));
        self::assertSame('page=1&sort=latest&tags[]=a&tags[]=b', $q->queryString(self::URL));
        self::assertSame('', $q->queryString('https://example.com/'));
        self::assertSame(0, $q->count('https://example.com/'));
    }

    public function testMutationsKeepTheRestOfTheUrl(): void
    {
        $q = $this->queries;

        self::assertSame(
            'https://example.com/products?page=2&sort=latest&tags[]=a&tags[]=b#list',
            $q->set(self::URL, 'page', 2)->toString(),
        );
        self::assertSame(
            'https://example.com/products?page=1&sort=latest&tags[]=a&tags[]=b&q=x#list',
            $q->add(self::URL, 'q', 'x')->toString(),
        );
        self::assertSame(
            'https://example.com/products?page=1&tags[]=a&tags[]=b#list',
            $q->remove(self::URL, 'sort')->toString(),
        );
        self::assertSame('https://example.com/products#list', $q->clear(self::URL)->toString());
        self::assertSame('https://example.com/products?page=1#list', $q->only(self::URL, ['page'])->toString());
        self::assertSame(
            'https://example.com/products?sort=latest#list',
            $q->except(self::URL, ['page', 'tags'])->toString(),
        );
    }

    public function testStaticApiExample(): void
    {
        self::assertSame(
            'https://example.com/products?page=2&sort=latest',
            $this->queries->add('https://example.com/products', ['page' => 2, 'sort' => 'latest'])->toString(),
        );
    }

    public function testUpdateMergeReplace(): void
    {
        $q = $this->queries;

        self::assertSame('https://x.com/?a=2', $q->update('https://x.com/?a=1', ['a' => 2, 'b' => 3])->toString());
        self::assertSame(
            ['f' => ['a' => '1', 'b' => '2']],
            $q->all($q->merge('https://x.com/?f[a]=1', ['f' => ['b' => 2]])),
        );
        self::assertSame('https://x.com/?z=9', $q->replace('https://x.com/?a=1&b=2', ['z' => 9])->toString());
    }

    public function testFilterSortRenameToggle(): void
    {
        $q = $this->queries;

        self::assertSame(
            'https://x.com/?a=1',
            $q->filter('https://x.com/?a=1&b=', static fn (mixed $v): bool => $v !== '')->toString(),
        );
        self::assertSame('https://x.com/?a=1&b=2', $q->sort('https://x.com/?b=2&a=1')->toString());
        self::assertSame('https://x.com/?search=1', $q->rename('https://x.com/?q=1', 'q', 'search')->toString());
        self::assertSame('https://x.com/', $q->toggle('https://x.com/?debug=1', 'debug')->toString());
        self::assertSame('https://x.com/?debug=1', $q->toggle('https://x.com/', 'debug', 1)->toString());
    }

    public function testRemovingTheLastParameterRemovesTheQuestionMark(): void
    {
        self::assertSame('https://x.com/a', $this->queries->remove('https://x.com/a?only=1', 'only')->toString());
    }

    public function testNoOpLeavesUrlUntouched(): void
    {
        self::assertSame('https://x.com/?', $this->queries->remove('https://x.com/?', 'missing')->toString());
        self::assertSame(
            'https://x.com/?a=1&&b=2',
            $this->queries->remove('https://x.com/?a=1&&b=2', 'missing')->toString(),
        );
    }

    public function testAcceptsComponentsAndToQuery(): void
    {
        $url = URLComponents::fromString('https://x.com/?a=1');

        self::assertSame('a=1&b=2', $this->queries->add($url, 'b', 2)->query());
        self::assertSame(['a' => '1'], $this->queries->toQuery($url)->toArray());
    }

    public function testImmutability(): void
    {
        $url = URLComponents::fromString('https://x.com/?a=1');
        $this->queries->set($url, 'a', 2);

        self::assertSame('https://x.com/?a=1', $url->toString());
    }

    public function testInvalidUrlThrows(): void
    {
        $this->expectException(InvalidURLException::class);

        $this->queries->get('https://exa mple.com/?a=1', 'a');
    }
}
