<?php

declare(strict_types=1);

namespace Himelali\URLKit\Managers;

use Himelali\URLKit\Exceptions\URLException;
use Transliterator;

/**
 * URL slugs.
 *
 *  - slug()/slugify(): ASCII slug ("Héllo Wörld!" gives "hello-world");
 *  - sanitize():       Unicode-preserving slug ("ঢাকা শহর" gives "ঢাকা-শহর") for IRI paths;
 *  - transliterate():  text to ASCII;
 *  - unslug(), slugToTitle(), isSlug().
 *
 * Transliteration uses ext-intl ("Any-Latin; Latin-ASCII") when available, so most scripts
 * are romanized. Without ext-intl a built-in map covers Latin letters with diacritics and other
 * characters are dropped. iconv() is deliberately not used: its output depends on the system locale.
 */
final class SlugManager
{
    /**
     * Latin characters that do not decompose into ASCII letter + combining mark.
     *
     * @var array<string, string>
     */
    private const SPECIAL = [
        'ß' => 'ss', 'ẞ' => 'SS', 'Æ' => 'AE', 'æ' => 'ae', 'Œ' => 'OE', 'œ' => 'oe', 'Ø' => 'O', 'ø' => 'o',
        'Đ' => 'D', 'đ' => 'd', 'Ð' => 'D', 'ð' => 'd', 'Þ' => 'TH', 'þ' => 'th', 'Ł' => 'L', 'ł' => 'l',
        'Ħ' => 'H', 'ħ' => 'h', 'ı' => 'i', 'Ŧ' => 'T', 'ŧ' => 't', 'ĸ' => 'k', 'Ŋ' => 'N', 'ŋ' => 'n',
        '€' => 'EUR', '£' => 'GBP', '©' => '(c)', '®' => '(r)', '™' => 'TM', '–' => '-', '—' => '-',
        '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...',
    ];

    /**
     * Base letters for precomposed Latin-1 Supplement and Latin Extended-A letters with diacritics.
     *
     * @var array<string, string>
     */
    private const DIACRITICS = [
        'A' => 'ÀÁÂÃÄÅĀĂĄ', 'a' => 'àáâãäåāăą', 'C' => 'ÇĆĈĊČ', 'c' => 'çćĉċč', 'D' => 'Ď', 'd' => 'ď',
        'E' => 'ÈÉÊËĒĔĖĘĚ', 'e' => 'èéêëēĕėęě', 'G' => 'ĜĞĠĢ', 'g' => 'ĝğġģ', 'H' => 'Ĥ', 'h' => 'ĥ',
        'I' => 'ÌÍÎÏĨĪĬĮİ', 'i' => 'ìíîïĩīĭį', 'J' => 'Ĵ', 'j' => 'ĵ', 'K' => 'Ķ', 'k' => 'ķ',
        'L' => 'ĹĻĽĿ', 'l' => 'ĺļľŀ', 'N' => 'ÑŃŅŇ', 'n' => 'ñńņňŉ', 'O' => 'ÒÓÔÕÖŌŎŐ', 'o' => 'òóôõöōŏő',
        'R' => 'ŔŖŘ', 'r' => 'ŕŗř', 'S' => 'ŚŜŞŠ', 's' => 'śŝşš', 'T' => 'ŢŤ', 't' => 'ţť',
        'U' => 'ÙÚÛÜŨŪŬŮŰŲ', 'u' => 'ùúûüũūŭůűų', 'W' => 'Ŵ', 'w' => 'ŵ', 'Y' => 'ÝŶŸ', 'y' => 'ýÿŷ',
        'Z' => 'ŹŻŽ', 'z' => 'źżž',
    ];

    /**
     * Lowercase ASCII slug: letters and digits separated by $separator.
     */
    public function slug(string $text, string $separator = '-'): string
    {
        self::assertSeparator($separator);

        $ascii = strtolower($this->transliterate($text));
        $ascii = str_replace(["'", '"'], '', $ascii);

        return implode($separator, preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * Alias of slug().
     */
    public function slugify(string $text, string $separator = '-'): string
    {
        return $this->slug($text, $separator);
    }

    /**
     * Unicode slug: letters, marks and digits of any script are kept (lowercased where possible),
     * everything else becomes $separator. Use it for IRI paths; percent-encoding happens later.
     */
    public function sanitize(string $text, string $separator = '-'): string
    {
        self::assertSeparator($separator);

        if (preg_match('//u', $text) !== 1) {
            return $this->slug($text, $separator); // Invalid UTF-8: fall back to ASCII.
        }

        $lower = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        $lower = str_replace(["'", '"', '’'], '', $lower);

        return implode($separator, preg_split('/[^\p{L}\p{M}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * ASCII transliteration ("Ærøskøbing" gives "AEroskobing").
     */
    public function transliterate(string $text): string
    {
        if (class_exists(Transliterator::class)) {
            $transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
            $result = $transliterator?->transliterate($text);
            if (is_string($result)) {
                return preg_replace('/[^\x20-\x7E]/', '', $result) ?? '';
            }
        }

        $text = strtr($text, self::SPECIAL);
        foreach (self::DIACRITICS as $base => $characters) {
            $text = str_replace(preg_split('//u', $characters, -1, PREG_SPLIT_NO_EMPTY) ?: [], $base, $text);
        }

        return preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
    }

    /**
     * "hello-world" gives "hello world".
     */
    public function unslug(string $slug, string $separator = '-'): string
    {
        self::assertSeparator($separator);

        return trim(preg_replace('/\s+/', ' ', str_replace($separator, ' ', $slug)) ?? '');
    }

    /**
     * Whether the value is a lowercase ASCII slug ("hello-world", "a1-b2").
     */
    public function isSlug(string $value, string $separator = '-'): bool
    {
        self::assertSeparator($separator);
        $sep = preg_quote($separator, '/');

        return preg_match('/^[a-z0-9]+(?:' . $sep . '[a-z0-9]+)*$/D', $value) === 1;
    }

    /**
     * "hello-big-world" gives "Hello Big World".
     */
    public function slugToTitle(string $slug, string $separator = '-'): string
    {
        return ucwords($this->unslug($slug, $separator));
    }

    private static function assertSeparator(string $separator): void
    {
        if ($separator === '' || preg_match('/[A-Za-z0-9]/', $separator) === 1) {
            throw URLException::invalidArgument(
                'A slug separator must be non-empty and cannot contain letters or digits.',
            );
        }
    }
}
