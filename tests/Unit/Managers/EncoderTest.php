<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\Support\Syntax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncoderTest extends TestCase
{
    private Encoder $encoder;

    protected function setUp(): void
    {
        $this->encoder = new Encoder();
    }

    public function testFormEncodingUsesPlusForSpaces(): void
    {
        self::assertSame('a+b%26c', $this->encoder->encode('a b&c'));
        self::assertSame('a b&c', $this->encoder->decode('a+b%26c'));
    }

    public function testRawEncodingFollowsRfc3986(): void
    {
        self::assertSame('a%20b%2Bc~', $this->encoder->rawEncode('a b+c~'));
        self::assertSame('a b+c', $this->encoder->rawDecode('a%20b+c'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paths(): iterable
    {
        yield 'space' => ['/my file.pdf', '/my%20file.pdf'];
        yield 'keeps slashes and pchar' => ["/a/b;c=d:e@f!$&'()*+,", "/a/b;c=d:e@f!$&'()*+,"];
        yield 'does not double encode' => ['/a%20b/c%2Fd', '/a%20b/c%2Fd'];
        yield 'encodes lone percent' => ['/100%', '/100%25'];
        yield 'encodes invalid escape' => ['/%zz', '/%25zz'];
        yield 'encodes query and fragment delimiters' => ['/a?b#c', '/a%3Fb%23c'];
        yield 'encodes unicode as utf-8 bytes' => ['/ঢাকা', '/%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE'];
        yield 'encodes unsafe characters' => ['/<a>|"\\^`{}', '/%3Ca%3E%7C%22%5C%5E%60%7B%7D'];
    }

    #[DataProvider('paths')]
    public function testEncodePath(string $input, string $expected): void
    {
        self::assertSame($expected, $this->encoder->encodePath($input));
        self::assertTrue(Syntax::isValidPath($expected));
    }

    #[DataProvider('paths')]
    public function testEncodePathIsIdempotent(string $input, string $expected): void
    {
        $once = $this->encoder->encodePath($input);
        self::assertSame($expected, $once);

        self::assertSame($once, $this->encoder->encodePath($once));
    }

    public function testDecodePathKeepsEncodedSlashes(): void
    {
        self::assertSame('/a b/c%2Fd/e%2fF', $this->encoder->decodePath('/a%20b/c%2Fd/e%2fF'));
    }

    public function testSegmentEncodingEncodesSlashes(): void
    {
        self::assertSame('a%2Fb%20c', $this->encoder->encodeSegment('a/b c'));
        self::assertSame('a/b c', $this->encoder->decodeSegment('a%2Fb%20c'));
    }

    public function testQueryEncodingKeepsStructure(): void
    {
        self::assertSame('a=1&b=x%20y&tags[]=z&q=/?', $this->encoder->encodeQuery('a=1&b=x y&tags[]=z&q=/?'));
        self::assertSame('a%23b', $this->encoder->encodeQuery('a#b'));
    }

    public function testQueryComponentEncodingProtectsDelimiters(): void
    {
        self::assertSame('a%26b%3Dc%2Bd%23e%20f', $this->encoder->encodeQueryComponent('a&b=c+d#e f'));
    }

    public function testDecodeQueryTreatsPlusAsSpace(): void
    {
        self::assertSame('a b c', $this->encoder->decodeQuery('a+b%20c'));
    }

    public function testFragmentEncoding(): void
    {
        self::assertSame('section%201/?x', $this->encoder->encodeFragment('section 1/?x'));
        self::assertSame('section 1', $this->encoder->decodeFragment('section%201'));
    }

    public function testUserInfoEncoding(): void
    {
        self::assertSame('john%3Adoe%40x', $this->encoder->encodeUserInfo('john:doe@x'));
        self::assertSame('p%40ss:word%2F', $this->encoder->encodeUserInfo('p@ss:word/', true));
    }

    public function testNormalizeEncoding(): void
    {
        self::assertSame('/~user/a%2Fb%C3%A9', $this->encoder->normalizeEncoding('/%7euser/a%2fb%c3%a9'));
        self::assertSame('ABC-._~', $this->encoder->normalizeEncoding('%41%42%43%2D%2E%5F%7E'));
    }
}
