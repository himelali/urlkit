<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\InvalidURLException;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\ValueObjects\URLComponents;

/**
 * Finds URLs and e-mail addresses in free text.
 *
 * A URL candidate is "scheme://" followed by non-space characters. Trailing punctuation
 * (".", ",", ";", ":", "!", "?", quotes) and unbalanced closing brackets are trimmed, so
 * "(see https://example.com/a)." yields "https://example.com/a" while
 * "https://en.wikipedia.org/wiki/Foo_(bar)" is kept whole. Candidates are then parsed strictly and
 * skipped when invalid: nothing is guessed or repaired. Bare "www.example.com" is not a URL.
 */
final class ExtractionManager
{
    private const CANDIDATE = '~(?<![A-Za-z0-9+.\-])[A-Za-z][A-Za-z0-9+.\-]*://[^\s<>"`{}|\\\\^\x00-\x1F\x7F]+~u';

    /**
     * @var list<string>
     */
    public const DEFAULT_SCHEMES = ['http', 'https'];

    public function __construct(private readonly DomainManager $domains = new DomainManager())
    {
    }

    /**
     * Every URL in the text, in order (duplicates included).
     *
     * @param list<string> $schemes Accepted schemes (case-insensitive)
     *
     * @return list<string>
     */
    public function extractAll(string $text, array $schemes = self::DEFAULT_SCHEMES): array
    {
        return array_map(static fn (array $match): string => $match[0], $this->matches($text, $schemes));
    }

    /**
     * @param list<string> $schemes
     */
    public function extractFirst(string $text, array $schemes = self::DEFAULT_SCHEMES): ?string
    {
        return $this->extractAll($text, $schemes)[0] ?? null;
    }

    /**
     * Unique e-mail addresses (validated with FILTER_VALIDATE_EMAIL). Userinfo inside URLs
     * ("https://user@host") is not reported.
     *
     * @return list<string>
     */
    public function extractEmails(string $text): array
    {
        $text = $this->removeURLs($text, ' ', ['*']);
        preg_match_all(
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?'
            . '(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)+/',
            $text,
            $m,
        );

        $emails = [];
        foreach ($m[0] as $candidate) {
            $candidate = rtrim($candidate, '.');
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[$candidate] = true;
            }
        }

        return array_map(strval(...), array_keys($emails));
    }

    /**
     * Unique registrable domains of the URLs in the text (hostname when there is none, e.g. IPs).
     *
     * @param list<string> $schemes
     *
     * @return list<string>
     */
    public function extractDomains(string $text, array $schemes = self::DEFAULT_SCHEMES): array
    {
        $domains = [];
        foreach ($this->extractAll($text, $schemes) as $url) {
            $domain = $this->domains->extractDomain($url) ?? $this->domains->extractHostname($url);
            if ($domain !== null) {
                $domains[$domain] = true;
            }
        }

        return array_map(strval(...), array_keys($domains));
    }

    /**
     * Replaces every URL with a fixed string, or with the callback's result (it receives the URL).
     *
     * @param string|callable(string): string $replacement
     * @param list<string>                    $schemes     Use ['*'] for every scheme
     */
    public function replaceURLs(
        string $text,
        string|callable $replacement,
        array $schemes = self::DEFAULT_SCHEMES,
    ): string {
        $offset = 0;
        $result = '';

        foreach ($this->matches($text, $schemes) as [$url, $position]) {
            $result .= substr($text, $offset, $position - $offset);
            $result .= is_string($replacement) ? $replacement : $replacement($url);
            $offset = $position + strlen($url);
        }

        return $result . substr($text, $offset);
    }

    /**
     * @param list<string> $schemes Use ['*'] for every scheme
     */
    public function removeURLs(string $text, string $replacement = '', array $schemes = self::DEFAULT_SCHEMES): string
    {
        return $this->replaceURLs($text, $replacement, $schemes);
    }

    /**
     * @param list<string> $schemes
     *
     * @return list<array{0: string, 1: int}> URL and byte offset
     */
    private function matches(string $text, array $schemes): array
    {
        $pattern = preg_match('//u', $text) === 1 ? self::CANDIDATE : substr(self::CANDIDATE, 0, -1);
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) === false) {
            throw new URLException('URL extraction failed: ' . preg_last_error_msg());
        }

        $any = in_array('*', $schemes, true);
        $allowed = array_map(strtolower(...), $schemes);
        $found = [];

        foreach ($m[0] as [$candidate, $offset]) {
            $url = self::trim($candidate);

            try {
                $components = URLComponents::fromString($url);
            } catch (InvalidURLException) {
                continue;
            }

            if ($any || in_array(strtolower((string) $components->scheme()), $allowed, true)) {
                $found[] = [$url, $offset];
            }
        }

        return $found;
    }

    /**
     * Removes trailing punctuation and unbalanced closing brackets.
     */
    private static function trim(string $candidate): string
    {
        do {
            $before = $candidate;
            $candidate = rtrim($candidate, '.,;:!?\'*');

            foreach ([')' => '(', ']' => '['] as $close => $open) {
                if (
                    str_ends_with($candidate, $close)
                    && substr_count($candidate, $close) > substr_count($candidate, $open)
                ) {
                    $candidate = substr($candidate, 0, -1);
                }
            }
        } while ($candidate !== $before);

        return $candidate;
    }
}
