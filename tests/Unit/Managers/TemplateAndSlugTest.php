<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Managers;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\SlugManager;
use Himelali\URLKit\Managers\TemplateManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class TemplateAndSlugTest extends TestCase
{
    // ---------------------------------------------------------------- TemplateManager

    public function testCompileExpandFill(): void
    {
        $t = new TemplateManager();

        self::assertSame('/users/42', $t->compile('/users/{id}')->expand(['id' => 42]));
        self::assertSame('/users/42', $t->expand('/users/{id}{?page}', ['id' => 42]));
        self::assertSame('/users/42?page=2', $t->fill('/users/{id}{?page}', ['id' => 42, 'page' => 2]));
    }

    public function testFillRequiresEveryVariable(): void
    {
        $this->expectException(URLException::class);

        (new TemplateManager())->fill('/users/{id}{?page}', ['id' => 42]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function interpolations(): iterable
    {
        yield 'path' => ['/users/:id/posts/:post', ['id' => 5, 'post' => 'hello'], '/users/5/posts/hello'];
        yield 'encodes as one segment' => ['/files/:name', ['name' => 'a/b c'], '/files/a%2Fb%20c'];
        yield 'absolute url keeps scheme and port' => [
            'https://api.example.com:8443/v1/:resource',
            ['resource' => 'users'],
            'https://api.example.com:8443/v1/users',
        ];
        yield 'in query' => ['/search?q=:term', ['term' => 'a&b'], '/search?q=a%26b'];
        yield 'repeated' => ['/:x/:x', ['x' => 1], '/1/1'];
        yield 'digits after colon are not placeholders' => ['/time/12:30/:id', ['id' => 'x'], '/time/12:30/x'];
        yield 'enum and bool' => ['/:flag', ['flag' => true], '/1'];
    }

    /**
     * @param array<string, mixed> $variables
     */
    #[DataProvider('interpolations')]
    public function testInterpolate(string $template, array $variables, string $expected): void
    {
        self::assertSame($expected, (new TemplateManager())->interpolate($template, $variables));
    }

    public function testInterpolateRequiresValues(): void
    {
        $this->expectException(URLException::class);

        (new TemplateManager())->interpolate('/users/:id', []);
    }

    public function testInterpolateRejectsNull(): void
    {
        $this->expectException(URLException::class);

        (new TemplateManager())->interpolate('/users/:id', ['id' => null]);
    }

    public function testInterpolateRejectsUnsupportedValues(): void
    {
        $this->expectException(URLException::class);

        (new TemplateManager())->interpolate('/users/:id', ['id' => ['array']]);
    }

    public function testPlaceholders(): void
    {
        $t = new TemplateManager();

        self::assertSame(['id', 'page', 'sort'], $t->extractPlaceholders('/users/{id}{?page,sort}{&page}'));
        self::assertTrue($t->hasPlaceholder('/users/{id}'));
        self::assertTrue($t->hasPlaceholder('/users/{id}', 'id'));
        self::assertFalse($t->hasPlaceholder('/users/{id}', 'page'));
        self::assertFalse($t->hasPlaceholder('/users/static'));
    }

    // ---------------------------------------------------------------- SlugManager

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function asciiSlugs(): iterable
    {
        yield 'simple' => ['Hello World', 'hello-world'];
        yield 'punctuation' => ['  Hello,   World!! ', 'hello-world'];
        yield 'diacritics' => ['Crème Brûlée à la Française', 'creme-brulee-a-la-francaise'];
        yield 'german' => ['Straße Größe', 'strasse-grosse'];
        yield 'nordic' => ['Ærøskøbing', 'aeroskobing'];
        yield 'apostrophes are dropped' => ["Don't Stop", 'dont-stop'];
        yield 'digits' => ['PHP 8.2 Release', 'php-8-2-release'];
        yield 'separators collapse' => ['a -- b __ c', 'a-b-c'];
        yield 'empty' => ['', ''];
        yield 'only symbols' => ['!!!', ''];
    }

    #[DataProvider('asciiSlugs')]
    public function testSlug(string $text, string $expected): void
    {
        $slugs = new SlugManager();

        self::assertSame($expected, $slugs->slug($text));
        self::assertSame($expected, $slugs->slugify($text));
    }

    #[RequiresPhpExtension('intl')]
    public function testSlugRomanizesOtherScripts(): void
    {
        $slugs = new SlugManager();

        self::assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slugs->slug('ঢাকা শহর'));
        self::assertSame('moskva', $slugs->slug('Москва'));
        self::assertSame('athena', $slugs->slug('Αθήνα'));
    }

    public function testCustomSeparator(): void
    {
        $slugs = new SlugManager();

        self::assertSame('hello_big_world', $slugs->slug('Hello Big World', '_'));
        self::assertSame('Hello Big World', $slugs->slugToTitle('hello_big_world', '_'));
        self::assertTrue($slugs->isSlug('hello_world', '_'));
    }

    public function testInvalidSeparatorThrows(): void
    {
        $this->expectException(URLException::class);

        (new SlugManager())->slug('x', 'a');
    }

    public function testSanitizeKeepsUnicode(): void
    {
        $slugs = new SlugManager();

        self::assertSame('ঢাকা-শহর', $slugs->sanitize('ঢাকা শহর!'));
        self::assertSame('hello-world', $slugs->sanitize('Hello, World'));
        self::assertSame('東京-タワー', $slugs->sanitize('東京 タワー'));
        self::assertSame('ascii', $slugs->sanitize("\xC3\x28ascii"), 'Invalid UTF-8 falls back to the ASCII slug.');
    }

    public function testTransliterate(): void
    {
        $slugs = new SlugManager();

        self::assertSame('Creme Brulee', $slugs->transliterate('Crème Brûlée'));
        self::assertSame('AEroskobing', $slugs->transliterate('Ærøskøbing'));
        self::assertSame('plain', $slugs->transliterate('plain'));
    }

    public function testUnslugTitleAndCheck(): void
    {
        $slugs = new SlugManager();

        self::assertSame('hello big world', $slugs->unslug('hello-big--world'));
        self::assertSame('Hello Big World', $slugs->slugToTitle('hello-big-world'));
        self::assertTrue($slugs->isSlug('hello-world-2'));
        self::assertFalse($slugs->isSlug('Hello-World'));
        self::assertFalse($slugs->isSlug('hello--world'));
        self::assertFalse($slugs->isSlug('-hello'));
        self::assertFalse($slugs->isSlug(''));
    }
}
