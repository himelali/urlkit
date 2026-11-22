<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

use Himelali\URLKit\Contracts\DNSResolverInterface;
use Himelali\URLKit\Contracts\HttpTransportInterface;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Security\SecurityPolicy;

/**
 * Immutable library configuration. Every option has a safe default.
 */
final readonly class Config
{
    /**
     * @param list<string>                $trackingParameters  Names removed by removeTrackingParameters() and
     *                                                         canonicalize(); case-insensitive, and a trailing
     *                                                         "*" matches a prefix
     * @param string|null                 $publicSuffixList    Path to a custom Public Suffix List (.dat or
     *                                                         compiled .php); null uses the bundled snapshot
     * @param SecurityPolicy              $securityPolicy      Default policy for security checks
     * @param DNSResolverInterface|null   $dnsResolver         Resolver for explicit DNS checks; null uses
     *                                                         NativeDNSResolver
     * @param string|null                 $signingKey          Key for signed URLs (at least 32 bytes); null
     *                                                         disables signing
     * @param list<string>                $previousSigningKeys Keys still accepted when verifying (key rotation)
     * @param string|null                 $assetUrl            Base for asset(); null uses the application root
     * @param string|null                 $cdnUrl              Base for cdn(); null falls back to assetUrl
     * @param string|null                 $storageUrl          Base for storage(); null uses "<asset base>/storage"
     * @param string|null                 $publicPath          Filesystem path of the public directory (for versioned())
     * @param array<string, string>       $assetDirectories    Directories used by image(), media() and file()
     * @param HttpTransportInterface|null $httpTransport       Transport for network diagnostics; null uses
     *                                                         CurlTransport
     * @param int                         $maxRedirects        Redirects followed by the network diagnostics
     * @param float                       $httpTimeout         Seconds per request for the network diagnostics
     */
    public function __construct(
        public array $trackingParameters = Normalizer::DEFAULT_TRACKING_PARAMETERS,
        public ?string $publicSuffixList = null,
        public SecurityPolicy $securityPolicy = new SecurityPolicy(),
        public ?DNSResolverInterface $dnsResolver = null,
        public ?string $signingKey = null,
        public array $previousSigningKeys = [],
        public ?string $assetUrl = null,
        public ?string $cdnUrl = null,
        public ?string $storageUrl = null,
        public ?string $publicPath = null,
        public array $assetDirectories = ['image' => 'images', 'media' => 'media', 'file' => 'files'],
        public ?HttpTransportInterface $httpTransport = null,
        public int $maxRedirects = 5,
        public float $httpTimeout = 5.0,
    ) {
    }

    /**
     * Builds a configuration from a framework config array with snake_case keys, e.g. Laravel's
     * config/urlkit.php. Missing keys and null values use the defaults; unknown keys and wrong
     * types throw, so a typo cannot silently disable an option.
     *
     * Keys: tracking_parameters, public_suffix_list, security (see SecurityPolicy::fromArray()),
     * signing_key, previous_signing_keys, asset_url, cdn_url, storage_url, public_path,
     * asset_directories, max_redirects, http_timeout.
     *
     * @param array<array-key, mixed> $options
     *
     * @throws URLException
     */
    public static function fromArray(array $options): self
    {
        $read = new OptionReader($options, 'urlkit', [
            'tracking_parameters', 'public_suffix_list', 'security', 'signing_key', 'previous_signing_keys',
            'asset_url', 'cdn_url', 'storage_url', 'public_path', 'asset_directories', 'max_redirects', 'http_timeout',
        ]);
        $defaults = new self();

        return new self(
            trackingParameters: $read->stringList('tracking_parameters') ?? $defaults->trackingParameters,
            publicSuffixList: $read->string('public_suffix_list'),
            securityPolicy: SecurityPolicy::fromArray($read->array('security') ?? []),
            signingKey: $read->string('signing_key'),
            previousSigningKeys: $read->stringList('previous_signing_keys') ?? [],
            assetUrl: $read->string('asset_url'),
            cdnUrl: $read->string('cdn_url'),
            storageUrl: $read->string('storage_url'),
            publicPath: $read->string('public_path'),
            assetDirectories: $read->stringMap('asset_directories') ?? $defaults->assetDirectories,
            maxRedirects: $read->int('max_redirects') ?? $defaults->maxRedirects,
            httpTimeout: $read->float('http_timeout') ?? $defaults->httpTimeout,
        );
    }
}
