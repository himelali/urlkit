<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\ValueObjects;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class URLTemplateTest extends TestCase
{
    /**
     * Variables from RFC 6570 section 3.2.
     */
    private const VARIABLES = [
        'count' => ['one', 'two', 'three'],
        'dom' => ['example', 'com'],
        'dub' => 'me/too',
        'hello' => 'Hello World!',
        'half' => '50%',
        'var' => 'value',
        'who' => 'fred',
        'base' => 'http://example.com/home/',
        'path' => '/foo/bar',
        'list' => ['red', 'green', 'blue'],
        'keys' => ['semi' => ';', 'dot' => '.', 'comma' => ','],
        'v' => '6',
        'x' => '1024',
        'y' => '768',
        'empty' => '',
        'empty_keys' => [],
        'undef' => null,
    ];

    /**
     * Every example from RFC 6570 sections 3.2.1 to 3.2.9.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function rfcExamples(): iterable
    {
        $examples = [
            // 3.2.1 Variable expansion
            '{count}' => 'one,two,three',
            '{count*}' => 'one,two,three',
            '{/count}' => '/one,two,three',
            '{/count*}' => '/one/two/three',
            '{;count}' => ';count=one,two,three',
            '{;count*}' => ';count=one;count=two;count=three',
            '{?count}' => '?count=one,two,three',
            '{?count*}' => '?count=one&count=two&count=three',
            '{&count*}' => '&count=one&count=two&count=three',
            // 3.2.2 Simple string expansion
            '{var}' => 'value',
            '{hello}' => 'Hello%20World%21',
            '{half}' => '50%25',
            'O{empty}X' => 'OX',
            'O{undef}X' => 'OX',
            '{x,y}' => '1024,768',
            '{x,hello,y}' => '1024,Hello%20World%21,768',
            '?{x,empty}' => '?1024,',
            '?{x,undef}' => '?1024',
            '?{undef,y}' => '?768',
            '{var:3}' => 'val',
            '{var:30}' => 'value',
            '{list}' => 'red,green,blue',
            '{list*}' => 'red,green,blue',
            '{keys}' => 'semi,%3B,dot,.,comma,%2C',
            '{keys*}' => 'semi=%3B,dot=.,comma=%2C',
            // 3.2.3 Reserved expansion
            '{+var}' => 'value',
            '{+hello}' => 'Hello%20World!',
            '{+half}' => '50%25',
            '{base}index' => 'http%3A%2F%2Fexample.com%2Fhome%2Findex',
            '{+base}index' => 'http://example.com/home/index',
            'O{+empty}X' => 'OX',
            'O{+undef}X' => 'OX',
            '{+path}/here' => '/foo/bar/here',
            'here?ref={+path}' => 'here?ref=/foo/bar',
            'up{+path}{var}/here' => 'up/foo/barvalue/here',
            '{+x,hello,y}' => '1024,Hello%20World!,768',
            '{+path,x}/here' => '/foo/bar,1024/here',
            '{+path:6}/here' => '/foo/b/here',
            '{+list}' => 'red,green,blue',
            '{+list*}' => 'red,green,blue',
            '{+keys}' => 'semi,;,dot,.,comma,,',
            '{+keys*}' => 'semi=;,dot=.,comma=,',
            // 3.2.4 Fragment expansion
            '{#var}' => '#value',
            '{#hello}' => '#Hello%20World!',
            '{#half}' => '#50%25',
            'foo{#empty}' => 'foo#',
            'foo{#undef}' => 'foo',
            '{#x,hello,y}' => '#1024,Hello%20World!,768',
            '{#path,x}/here' => '#/foo/bar,1024/here',
            '{#path:6}/here' => '#/foo/b/here',
            '{#list}' => '#red,green,blue',
            '{#list*}' => '#red,green,blue',
            '{#keys}' => '#semi,;,dot,.,comma,,',
            '{#keys*}' => '#semi=;,dot=.,comma=,',
            // 3.2.5 Label expansion
            '{.who}' => '.fred',
            '{.who,who}' => '.fred.fred',
            '{.half,who}' => '.50%25.fred',
            'www{.dom*}' => 'www.example.com',
            'X{.var}' => 'X.value',
            'X{.empty}' => 'X.',
            'X{.undef}' => 'X',
            'X{.var:3}' => 'X.val',
            'X{.list}' => 'X.red,green,blue',
            'X{.list*}' => 'X.red.green.blue',
            'X{.keys}' => 'X.semi,%3B,dot,.,comma,%2C',
            'X{.keys*}' => 'X.semi=%3B.dot=..comma=%2C',
            'X{.empty_keys}' => 'X',
            'X{.empty_keys*}' => 'X',
            // 3.2.6 Path segment expansion
            '{/who}' => '/fred',
            '{/who,who}' => '/fred/fred',
            '{/half,who}' => '/50%25/fred',
            '{/who,dub}' => '/fred/me%2Ftoo',
            '{/var}' => '/value',
            '{/var,empty}' => '/value/',
            '{/var,undef}' => '/value',
            '{/var,x}/here' => '/value/1024/here',
            '{/var:1,var}' => '/v/value',
            '{/list}' => '/red,green,blue',
            '{/list*}' => '/red/green/blue',
            '{/list*,path:4}' => '/red/green/blue/%2Ffoo',
            '{/keys}' => '/semi,%3B,dot,.,comma,%2C',
            '{/keys*}' => '/semi=%3B/dot=./comma=%2C',
            // 3.2.7 Path-style parameter expansion
            '{;who}' => ';who=fred',
            '{;half}' => ';half=50%25',
            '{;empty}' => ';empty',
            '{;v,empty,who}' => ';v=6;empty;who=fred',
            '{;v,bar,who}' => ';v=6;who=fred',
            '{;x,y}' => ';x=1024;y=768',
            '{;x,y,empty}' => ';x=1024;y=768;empty',
            '{;x,y,undef}' => ';x=1024;y=768',
            '{;hello:5}' => ';hello=Hello',
            '{;list}' => ';list=red,green,blue',
            '{;list*}' => ';list=red;list=green;list=blue',
            '{;keys}' => ';keys=semi,%3B,dot,.,comma,%2C',
            '{;keys*}' => ';semi=%3B;dot=.;comma=%2C',
            // 3.2.8 Form-style query expansion
            '{?who}' => '?who=fred',
            '{?half}' => '?half=50%25',
            '{?x,y}' => '?x=1024&y=768',
            '{?x,y,empty}' => '?x=1024&y=768&empty=',
            '{?x,y,undef}' => '?x=1024&y=768',
            '{?var:3}' => '?var=val',
            '{?list}' => '?list=red,green,blue',
            '{?list*}' => '?list=red&list=green&list=blue',
            '{?keys}' => '?keys=semi,%3B,dot,.,comma,%2C',
            '{?keys*}' => '?semi=%3B&dot=.&comma=%2C',
            // 3.2.9 Form-style query continuation
            '{&who}' => '&who=fred',
            '{&half}' => '&half=50%25',
            '?fixed=yes{&x}' => '?fixed=yes&x=1024',
            '{&x,y,empty}' => '&x=1024&y=768&empty=',
            '{&var:3}' => '&var=val',
            '{&list}' => '&list=red,green,blue',
            '{&list*}' => '&list=red&list=green&list=blue',
            '{&keys}' => '&keys=semi,%3B,dot,.,comma,%2C',
            '{&keys*}' => '&semi=%3B&dot=.&comma=%2C',
        ];

        foreach ($examples as $template => $expected) {
            yield $template => [$template, $expected];
        }
    }

    #[DataProvider('rfcExamples')]
    public function testRfc6570Examples(string $template, string $expected): void
    {
        self::assertSame($expected, (new URLTemplate($template))->expand(self::VARIABLES));
    }

    public function testTypicalApiTemplate(): void
    {
        $template = new URLTemplate('https://api.example.com/users/{id}/posts{?page,sort,tags*}{#section}');

        self::assertSame(
            'https://api.example.com/users/42/posts?page=2&tags=a&tags=b%20c#top',
            $template->expand(['id' => 42, 'page' => 2, 'tags' => ['a', 'b c'], 'section' => 'top']),
        );
        self::assertSame('https://api.example.com/users/42/posts', $template->expand(['id' => 42]));
        self::assertSame(['id', 'page', 'sort', 'tags', 'section'], $template->variables());
        self::assertTrue($template->hasVariable('sort'));
        self::assertFalse($template->hasVariable('nope'));
    }

    public function testValueTypes(): void
    {
        $template = new URLTemplate('{a,b,c,d,e}');
        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return 's';
            }
        };

        self::assertSame(
            '1,0,2.5,s,x',
            $template->expand(['a' => true, 'b' => false, 'c' => 2.5, 'd' => $stringable, 'e' => 'x']),
        );
        self::assertSame(
            'a,c',
            (new URLTemplate('{list}'))->expand(['list' => ['a', null, 'c']]),
            'Null list members are skipped.',
        );
    }

    public function testUnicodePrefixCountsCharacters(): void
    {
        self::assertSame('%E0%A6%A2%E0%A6%BE', (new URLTemplate('{city:2}'))->expand(['city' => 'ঢাকা']));
    }

    public function testLiteralsAreEncoded(): void
    {
        self::assertSame('/a%20b/%25/x', (new URLTemplate('/a b/%/{v}'))->expand(['v' => 'x']));
        self::assertSame('/a%20b/', (new URLTemplate('/a%20b/'))->expand(), 'Existing escapes are kept.');
    }

    public function testStrictModeRequiresEveryVariable(): void
    {
        $template = new URLTemplate('/users/{id}{?page}');

        self::assertSame('/users/1?page=2', $template->expand(['id' => 1, 'page' => 2], strict: true));

        $this->expectException(URLException::class);
        $template->expand(['id' => 1], strict: true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'unclosed' => ['/users/{id'];
        yield 'stray close' => ['/users/id}'];
        yield 'nested' => ['/{a{b}}'];
        yield 'empty expression' => ['/{}'];
        yield 'reserved operator' => ['/{=x}'];
        yield 'reserved operator bang' => ['/{!x}'];
        yield 'invalid name' => ['/{a-b}'];
        yield 'space in name' => ['/{a b}'];
        yield 'zero prefix' => ['/{var:0}'];
        yield 'prefix too long' => ['/{var:10000}'];
        yield 'prefix and explode' => ['/{var:3*}'];
        yield 'empty varspec' => ['/{a,}'];
        yield 'leading dot' => ['/{.}'];
    }

    #[DataProvider('malformed')]
    public function testMalformedTemplatesThrow(string $template): void
    {
        $this->expectException(URLException::class);

        new URLTemplate($template);
    }

    public function testPrefixOnCompositeValueThrows(): void
    {
        $this->expectException(URLException::class);

        (new URLTemplate('{list:2}'))->expand(['list' => ['a', 'b']]);
    }

    public function testUnsupportedValueThrows(): void
    {
        $this->expectException(URLException::class);

        (new URLTemplate('{x}'))->expand(['x' => new \stdClass()]);
    }

    public function testSerialization(): void
    {
        $template = new URLTemplate('/a/{b}');

        self::assertSame('/a/{b}', (string) $template);
        self::assertSame('/a/{b}', $template->toString());
        self::assertSame('"\/a\/{b}"', json_encode($template));
    }
}
