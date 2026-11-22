<?php

declare(strict_types=1);

/*
 * Runs URLKit with NO vendor/ autoloader (so no Symfony polyfills) and prints JSON results.
 * Started by Unit\NoExtensionsTest with "php -n", i.e. without intl and mbstring.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Himelali\\URLKit\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Himelali\URLKit\Managers\DomainManager;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Managers\SlugManager;
use Himelali\URLKit\Security\Violation;
use Himelali\URLKit\ValueObjects\Domain;
use Himelali\URLKit\ValueObjects\Origin;

$attempt = static function (callable $call): array {
    try {
        return ['ok' => true, 'value' => $call()];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => get_class($e), 'message' => $e->getMessage()];
    }
};

$domains = new DomainManager();
$slugs = new SlugManager();
$security = new SecurityManager();

echo json_encode([
    'environment' => [
        'intl' => extension_loaded('intl'),
        'mbstring' => extension_loaded('mbstring'),
        'idn_to_ascii' => function_exists('idn_to_ascii'),
        'mb_strtolower' => function_exists('mb_strtolower'),
    ],
    'unicode_host_is_valid' => $attempt(static fn () => Domain::fromString('bücher.de')->isHostname()),
    'unicode_to_ascii' => $attempt(static fn () => Domain::fromString('bücher.de')->toAscii()),
    'punycode_to_unicode' => $attempt(static fn () => Domain::fromString('xn--bcher-kva.de')->toUnicode()),
    'ascii_normalized' => $attempt(static fn () => Domain::fromString('Example.COM.')->normalized()),
    'registrable_domain' => $attempt(static fn () => $domains->extractDomain('https://shop.example.co.uk')),
    'punycode_suffix' => $attempt(static fn () => $domains->extractPublicSuffix('xn--fsqu00a.xn--55qx5d.cn')),
    'unicode_hostname' => $attempt(static fn () => $domains->extractHostname('https://bücher.de/')),
    'unicode_domain' => $attempt(static fn () => $domains->extractDomain('https://bücher.de/')),
    'origin_equal' => $attempt(static function (): ?bool {
        $other = Origin::fromString('https://bÜcher.DE.');

        return $other === null ? null : Origin::fromString('https://BÜCHER.de')?->equals($other);
    }),
    'normalize_unicode_host' => $attempt(
        static fn () => (new Normalizer())->normalize('https://BÜCHER.de')->toString(),
    ),
    'canonicalize_unicode_host' => $attempt(
        static fn () => (new Normalizer())->canonicalize('https://bücher.de/')->toString(),
    ),
    // Security checks must fail closed when Unicode hosts cannot be mapped (UTS #46) like browsers do.
    'security' => $attempt(static function () use ($security): array {
        $verdicts = [];
        $urls = [
            'https://example.com/',
            'http://127.0.0.1/',
            'http://１２７.０.０.１/',
            'http://169。254。169。254/',
            'https://bücher.de/',
        ];
        foreach ($urls as $url) {
            $verdicts[$url] = array_map(
                static fn (Violation $v): string => $v->name,
                $security->check($url)->violations(),
            );
        }

        return $verdicts;
    }),
    'slug_latin' => $attempt(static fn () => $slugs->slug('Crème Brûlée, Straße')),
    'slug_cyrillic' => $attempt(static fn () => $slugs->slug('Москва')),
    'sanitize_cyrillic' => $attempt(static fn () => $slugs->sanitize('Москва Сити')),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
