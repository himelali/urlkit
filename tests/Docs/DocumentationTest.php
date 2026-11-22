<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Docs;

use Himelali\URLKit\UrlKit;
use Himelali\URLKit\UrlKitBuilder;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Keeps the documentation honest:
 *  - every ```php block in README.md and docs/*.md is executed (blocks of one file share variables);
 *  - "EXPR; // => VALUE" asserts that EXPR is identical to the PHP literal VALUE;
 *  - "EXPR; // throws Class" asserts that EXPR throws Class;
 *  - a block directly preceded by <!-- no-test --> is not executed (framework wiring, real I/O);
 *  - a block directly preceded by <!-- requires: intl --> runs only when that extension is loaded;
 *  - static calls on URLKit classes must name methods that exist, in every block;
 *  - docs/static-api.md and docs/fluent-api.md must mention every public method.
 */
final class DocumentationTest extends TestCase
{
    private const DEFAULT_IMPORTS = [
        'UrlKit' => 'Himelali\URLKit\UrlKit',
        'UrlKitBuilder' => 'Himelali\URLKit\UrlKitBuilder',
        'UrlKitCollection' => 'Himelali\URLKit\UrlKitCollection',
        'URLComponents' => 'Himelali\URLKit\ValueObjects\URLComponents',
        'URLQuery' => 'Himelali\URLKit\ValueObjects\URLQuery',
        'URLPath' => 'Himelali\URLKit\ValueObjects\URLPath',
        'URLTemplate' => 'Himelali\URLKit\ValueObjects\URLTemplate',
        'Domain' => 'Himelali\URLKit\ValueObjects\Domain',
        'Origin' => 'Himelali\URLKit\ValueObjects\Origin',
        'SecurityPolicy' => 'Himelali\URLKit\Security\SecurityPolicy',
        'Violation' => 'Himelali\URLKit\Security\Violation',
        'Config' => 'Himelali\URLKit\Support\Config',
        'Services' => 'Himelali\URLKit\Support\Services',
        'NativeURLResolver' => 'Himelali\URLKit\Integrations\Native\NativeURLResolver',
        'SignatureManager' => 'Himelali\URLKit\Managers\SignatureManager',
        'URLException' => 'Himelali\URLKit\Exceptions\URLException',
        'InvalidURLException' => 'Himelali\URLKit\Exceptions\InvalidURLException',
        'InvalidSchemeException' => 'Himelali\URLKit\Exceptions\InvalidSchemeException',
        'UnsafeURLException' => 'Himelali\URLKit\Exceptions\UnsafeURLException',
    ];

    /** Classes whose static calls in the docs are checked against the real API. */
    private const CHECKED_CLASSES = [
        'UrlKit' => UrlKit::class,
        'UrlKitBuilder' => UrlKitBuilder::class,
        'UrlKitCollection' => \Himelali\URLKit\UrlKitCollection::class,
        'SecurityPolicy' => \Himelali\URLKit\Security\SecurityPolicy::class,
        'Config' => \Himelali\URLKit\Support\Config::class,
        'Services' => \Himelali\URLKit\Support\Services::class,
        'SignatureManager' => \Himelali\URLKit\Managers\SignatureManager::class,
        'URLComponents' => \Himelali\URLKit\ValueObjects\URLComponents::class,
        'URLQuery' => \Himelali\URLKit\ValueObjects\URLQuery::class,
        'Domain' => \Himelali\URLKit\ValueObjects\Domain::class,
    ];

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documents(): iterable
    {
        $root = dirname(__DIR__, 2);

        foreach (['README.md', ...array_map('basename', glob($root . '/docs/*.md') ?: [])] as $file) {
            $path = $file === 'README.md' ? $root . '/README.md' : $root . '/docs/' . $file;
            yield $file => [$path];
        }
    }

    #[DataProvider('documents')]
    public function testExamplesRun(string $path): void
    {
        $blocks = array_values(array_filter(self::blocks($path), static fn (array $block): bool => !$block['skip']));
        if ($blocks === []) {
            $this->addToAssertionCount(1);

            return;
        }

        $imports = self::DEFAULT_IMPORTS;
        $body = '';
        foreach ($blocks as $block) {
            $body .= self::compile($block['code'], basename($path), $block['line'], $imports) . "\n";
        }

        $uses = '';
        foreach ($imports as $alias => $class) {
            $uses .= 'use ' . $class . ($alias === substr(
                $class,
                (int) strrpos($class, '\\') + 1,
            ) ? '' : ' as ' . $alias) . ";\n";
        }

        UrlKit::useServices(DocEnvironment::services());

        try {
            eval($uses . $body);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (Throwable $e) {
            self::fail(sprintf('%s: an example threw %s: %s', basename($path), $e::class, $e->getMessage()));
        }
    }

    #[DataProvider('documents')]
    public function testOnlyExistingMethodsAreDocumented(string $path): void
    {
        $text = (string) file_get_contents($path);
        $missing = [];

        foreach (self::CHECKED_CLASSES as $alias => $class) {
            preg_match_all('/(?<![\\\\\w])' . $alias . '::([A-Za-z_]\w*)\(/', $text, $m);
            foreach (array_unique($m[1]) as $method) {
                if (!method_exists($class, $method)) {
                    $missing[] = $alias . '::' . $method . '()';
                }
            }
        }

        self::assertSame([], $missing, basename($path) . ' documents methods that do not exist.');
    }

    public function testStaticApiReferenceIsComplete(): void
    {
        self::assertReferenceComplete(UrlKit::class, 'static-api.md');
    }

    public function testFluentApiReferenceIsComplete(): void
    {
        self::assertReferenceComplete(UrlKitBuilder::class, 'fluent-api.md');
    }

    public function testCollectionReferenceIsComplete(): void
    {
        self::assertReferenceComplete(\Himelali\URLKit\UrlKitCollection::class, 'collections.md');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linkedDocuments(): iterable
    {
        yield from self::documents();
        foreach (['CONTRIBUTING.md', 'SECURITY.md', 'CHANGELOG.md', '.github/release-notes/v1.0.0.md'] as $file) {
            yield $file => [dirname(__DIR__, 2) . '/' . $file];
        }
    }

    /**
     * Every relative link points to an existing file, and every #anchor to an existing heading
     * (GitHub's anchor rules).
     */
    #[DataProvider('linkedDocuments')]
    public function testRelativeLinksAndAnchorsResolve(string $path): void
    {
        $broken = [];
        $checked = 0;

        preg_match_all('/\[[^\]]*\]\(([^)\s]+)\)/', self::prose($path), $m);
        foreach ($m[1] as $link) {
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $link) === 1) {
                continue; // external (https:, mailto:)
            }

            [$file, $anchor] = array_pad(explode('#', $link, 2), 2, null);
            $target = $file === '' ? $path : dirname($path) . '/' . $file;
            $checked++;

            if (!file_exists($target)) {
                $broken[] = $link . ' (no such file)';
            } elseif (
                $anchor !== null
                && str_ends_with($target, '.md')
                && !in_array($anchor, self::anchors($target), true)
            ) {
                $broken[] = $link . ' (no such heading)';
            }
        }

        self::assertSame([], $broken, basename($path) . ' has broken links.');
        $this->addToAssertionCount($checked);
    }

    /**
     * The document without fenced code blocks and inline code, which may contain "[x](y)" text.
     */
    private static function prose(string $path): string
    {
        $text = (string) file_get_contents($path);
        $text = (string) preg_replace('/^```.*?^```/ms', '', $text);

        return (string) preg_replace('/`[^`\n]*`/', '', $text);
    }

    /**
     * @return list<string> heading anchors as GitHub generates them
     */
    private static function anchors(string $path): array
    {
        $anchors = [];
        $seen = [];

        preg_match_all(
            '/^#{1,6}[ \t]+(.+?)[ \t]*#*$/m',
            (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents($path)),
            $m,
        );
        foreach ($m[1] as $heading) {
            $slug = str_replace(
                ' ',
                '-',
                (string) preg_replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($heading)),
            );
            $anchors[] = isset($seen[$slug]) ? $slug . '-' . $seen[$slug] : $slug;
            $seen[$slug] = ($seen[$slug] ?? 0) + 1;
        }

        return $anchors;
    }

    /**
     * Assertion helper called from compiled examples.
     */
    public static function same(mixed $actual, mixed $expected, string $location): void
    {
        Assert::assertSame($expected, $actual, 'Documentation example at ' . $location);
    }

    public static function missingException(string $class, string $location): never
    {
        Assert::fail(sprintf('Documentation example at %s should throw %s.', $location, $class));
    }

    /**
     * @param class-string $class
     */
    private static function assertReferenceComplete(string $class, string $document): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/' . $document);
        $missing = [];

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if ($method->getDeclaringClass()->getName() !== $class || str_starts_with($name, '__')) {
                continue;
            }
            if (preg_match('/(?<![\w$])' . preg_quote($name, '/') . '\(/', $text) !== 1) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, $document . ' does not document these public methods.');
    }

    /**
     * @return list<array{code: string, line: int, skip: bool}>
     */
    private static function blocks(string $path): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents($path));
        preg_match_all(
            '/(?:<!--\s*(no-test|requires:\s*([a-z0-9_]+))\s*-->\s*\n)?```php\n(.*?)\n```/s',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        $blocks = [];
        foreach ($matches as $match) {
            $marker = $match[1][0];
            $extension = $match[2][0];
            $blocks[] = [
                'code' => (string) $match[3][0],
                'line' => substr_count(substr($text, 0, (int) $match[3][1]), "\n") + 1,
                // <!-- no-test --> never runs; <!-- requires: intl --> runs only where the extension is loaded.
                'skip' => $marker === 'no-test' || ($extension !== null && !extension_loaded($extension)),
            ];
        }

        return $blocks;
    }

    /**
     * @param array<string, string> $imports Collected imports (alias => class), updated in place
     */
    private static function compile(string $code, string $file, int $firstLine, array &$imports): string
    {
        $out = [];
        $buffer = [];
        $bufferLine = $firstLine;

        foreach (explode("\n", $code) as $offset => $line) {
            $trimmed = trim($line);

            if ($buffer === []) {
                if ($trimmed === '<?php' || str_starts_with($trimmed, 'declare(strict_types')) {
                    continue;
                }

                // Blank and comment-only lines never start a statement (so "use" lines after them are hoisted).
                if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#')) {
                    $out[] = $line;
                    continue;
                }

                if (preg_match('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;$/', $trimmed, $m) === 1) {
                    $imports[$m[2] ?? substr($m[1], (int) strrpos($m[1], '\\') + 1)] = ltrim($m[1], '\\');
                    continue;
                }

                $bufferLine = $firstLine + $offset;
            }

            $buffer[] = $line;

            if (self::isCompleteStatement(implode("\n", $buffer))) {
                $out[] = self::transform($buffer, $file . ':' . $bufferLine);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $out[] = implode("\n", $buffer);
        }

        return implode("\n", $out);
    }

    /**
     * A statement is complete when its brackets are balanced and it ends with ";" or "}".
     * PHP's tokenizer is used so that brackets inside strings (e.g. "{id}") are ignored.
     */
    private static function isCompleteStatement(string $code): bool
    {
        $depth = 0;
        $last = null;

        foreach (token_get_all('<?php ' . $code) as $token) {
            if (is_array($token)) {
                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                    $last = $token[1];
                }
                if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                }
                continue;
            }

            $depth += match ($token) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            $last = $token;
        }

        return $depth === 0 && ($last === ';' || $last === '}');
    }

    /**
     * Rewrites a statement whose last line carries a "// => VALUE" or "// throws Class" marker.
     *
     * @param non-empty-list<string> $lines
     */
    private static function transform(array $lines, string $location): string
    {
        $last = array_pop($lines);
        $head = $lines === [] ? '' : implode("\n", $lines) . "\n";

        if (preg_match('/^(.*?);\s*\/\/ => (.+)$/', $last, $m) === 1) {
            return sprintf('\%s::same(%s, %s, %s);', self::class, $head . $m[1], $m[2], var_export($location, true));
        }

        if (preg_match('/^(.*?);\s*\/\/ throws (\w+)/', $last, $m) === 1) {
            return sprintf(
                'try { %s; \%s::missingException(%s, %s); } catch (%s) {}',
                $head . $m[1],
                self::class,
                var_export($m[2], true),
                var_export($location, true),
                $m[2],
            );
        }

        return $head . $last;
    }
}
