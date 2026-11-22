<?php

declare(strict_types=1);

/*
 * Himelali URLKit configuration for Laravel.
 *
 * Publish with: php artisan vendor:publish --tag=urlkit-config
 * Every option is validated; unknown keys and wrong types throw an exception at boot.
 */

return [
    // Key for signed URLs (at least 32 bytes). Generate one with:
    // php -r "require 'vendor/autoload.php'; echo Himelali\URLKit\Managers\SignatureManager::generateKey(), PHP_EOL;"
    'signing_key' => env('URLKIT_SIGNING_KEY'),

    // Old keys that are still accepted when verifying, during key rotation (comma-separated in .env).
    'previous_signing_keys' => env('URLKIT_PREVIOUS_SIGNING_KEYS', ''),

    // Asset, CDN and storage bases. Null uses the application URL.
    'asset_url' => env('URLKIT_ASSET_URL', env('ASSET_URL')),
    'cdn_url' => env('URLKIT_CDN_URL'),
    'storage_url' => env('URLKIT_STORAGE_URL'),

    // Filesystem path used by UrlKit::versioned(); null uses public_path().
    'public_path' => null,

    'asset_directories' => [
        'image' => 'images',
        'media' => 'media',
        'file' => 'files',
    ],

    // Null keeps the built-in list (utm_*, gclid, fbclid, ...).
    'tracking_parameters' => null,

    // Path to a custom Public Suffix List (.dat or compiled .php); null uses the bundled snapshot.
    'public_suffix_list' => null,

    // Default policy for UrlKit::isSafeURL(), UrlKit::checkURL() and friends. Missing keys keep the strict defaults.
    'security' => [
        'allowed_schemes' => ['http', 'https'],
        'allow_relative' => false,
        'allow_credentials' => false,
        'allow_private_networks' => false,
        'allow_ip_addresses' => true,
        'allow_ambiguous_hosts' => false,
        'allow_unicode_hosts' => true,
        'allowed_ports' => null,
        'allowed_hosts' => null,
        'blocked_hosts' => [],
        'max_length' => 8192,
        'reject_encoded_control_characters' => true,
    ],

    // Network diagnostics (UrlKit::isReachable(), UrlKit::redirectChain(), ...).
    'max_redirects' => 5,
    'http_timeout' => 5.0,
];
