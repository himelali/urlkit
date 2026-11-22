<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Support;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Support\PublicSuffixList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class PublicSuffixListTest extends TestCase
{
    private const SAMPLE = <<<'DAT'
        // ===BEGIN ICANN DOMAINS===
        com
        uk
        co.uk
        *.ck
        !www.ck
        jp
        *.kawasaki.jp
        !city.kawasaki.jp
        // comment line
        公司.cn   trailing-comment-is-ignored
        // ===END ICANN DOMAINS===
        // ===BEGIN PRIVATE DOMAINS===
        github.io
        // ===END PRIVATE DOMAINS===
        DAT;

    public function testParse(): void
    {
        $rules = PublicSuffixList::parse(self::SAMPLE);

        self::assertSame(PublicSuffixList::ICANN, $rules['co.uk']);
        self::assertSame(PublicSuffixList::ICANN, $rules['*.ck']);
        self::assertSame(PublicSuffixList::ICANN, $rules['!www.ck']);
        self::assertSame(PublicSuffixList::PRIVATE, $rules['github.io']);
        self::assertArrayNotHasKey('// comment line', $rules);
    }

    #[RequiresPhpExtension('intl')]
    public function testParseConvertsUnicodeRulesWithoutSplittingMultibyteCharacters(): void
    {
        // "公" is E5 85 AC: byte 0x85 must not be treated as whitespace or a line break.
        self::assertArrayHasKey('xn--55qx5d.cn', PublicSuffixList::parse(self::SAMPLE));
    }

    #[RequiresPhpExtension('intl')]
    public function testUnicodeWildcardAndExceptionRulesKeepTheirPrefix(): void
    {
        $rules = PublicSuffixList::parse(
            "// ===BEGIN ICANN DOMAINS===\n*.公司.cn\n!例.公司.cn\n// ===END ICANN DOMAINS===\n",
        );

        self::assertSame(
            ['*.xn--55qx5d.cn' => PublicSuffixList::ICANN, '!xn--fsq.xn--55qx5d.cn' => PublicSuffixList::ICANN],
            $rules,
        );
    }

    /**
     * Cases from the official PSL test suite (publicsuffix/list tests/test_psl.txt) that apply to the sample list.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function registrableDomains(): iterable
    {
        yield 'tld only' => ['com', null];
        yield 'simple' => ['example.com', 'example.com'];
        yield 'subdomain' => ['b.example.com', 'example.com'];
        yield 'deep subdomain' => ['a.b.example.com', 'example.com'];
        yield 'multi-label suffix' => ['example.co.uk', 'example.co.uk'];
        yield 'multi-label suffix itself' => ['co.uk', null];
        yield 'wildcard tld' => ['c.ck', null];
        yield 'wildcard' => ['b.c.ck', 'b.c.ck'];
        yield 'wildcard deep' => ['a.b.c.ck', 'b.c.ck'];
        yield 'exception' => ['www.ck', 'www.ck'];
        yield 'exception subdomain' => ['www.www.ck', 'www.ck'];
        yield 'nested wildcard' => ['c.kawasaki.jp', null];
        yield 'nested wildcard domain' => ['b.c.kawasaki.jp', 'b.c.kawasaki.jp'];
        yield 'nested exception' => ['city.kawasaki.jp', 'city.kawasaki.jp'];
        yield 'nested exception subdomain' => ['b.city.kawasaki.jp', 'city.kawasaki.jp'];
        yield 'unlisted tld' => ['example.example', 'example.example'];
        yield 'unlisted tld itself' => ['example', null];
        yield 'private' => ['user.github.io', 'user.github.io'];
        yield 'mixed case and trailing dot' => ['WWW.Example.COM.', 'example.com'];
        yield 'empty' => ['', null];
        yield 'leading dot' => ['.example.com', null];
        yield 'ip' => ['127.0.0.1', null];
    }

    #[DataProvider('registrableDomains')]
    public function testRegistrableDomain(string $host, ?string $expected): void
    {
        self::assertSame($expected, $this->sampleList()->registrableDomain($host));
    }

    public function testPublicSuffixSubdomainAndPrivateRules(): void
    {
        $list = $this->sampleList();

        self::assertSame('co.uk', $list->publicSuffix('a.example.co.uk'));
        self::assertSame('a', $list->subdomain('a.example.co.uk'));
        self::assertNull($list->subdomain('example.co.uk'));
        self::assertTrue($list->isPublicSuffix('github.io'));
        self::assertFalse($list->isPublicSuffix('github.io', includePrivate: false));
        self::assertSame('github.io', $list->registrableDomain('user.github.io', includePrivate: false));
        self::assertSame('example', $list->publicSuffix('example'));
        self::assertNull($list->publicSuffix('::1'));
    }

    public function testBundledListIsLoadedLazily(): void
    {
        $list = new PublicSuffixList();

        self::assertFileExists(PublicSuffixList::bundledPath());
        self::assertSame('example.co.uk', $list->registrableDomain('www.example.co.uk'));
        self::assertSame('blogspot.com', $list->publicSuffix('x.blogspot.com'));
    }

    public function testMissingFileThrowsOnFirstLookup(): void
    {
        $list = new PublicSuffixList(__DIR__ . '/does-not-exist.dat');

        $this->expectException(URLException::class);
        $list->publicSuffix('example.com');
    }

    public function testCompiledFileMustReturnArray(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'psl') . '.php';
        file_put_contents($file, '<?php return "nope";');

        try {
            $this->expectException(URLException::class);
            (new PublicSuffixList($file))->publicSuffix('example.com');
        } finally {
            unlink($file);
        }
    }

    private function sampleList(): PublicSuffixList
    {
        $file = tempnam(sys_get_temp_dir(), 'psl');
        self::assertIsString($file);
        file_put_contents($file, self::SAMPLE);

        $list = new PublicSuffixList($file);
        $list->publicSuffix('warm.up'); // force loading while the file exists
        unlink($file);

        return $list;
    }
}
