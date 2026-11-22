<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Unit\Support;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Security\SecurityPolicy;
use Himelali\URLKit\Support\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testEmptyArrayGivesDefaults(): void
    {
        $config = Config::fromArray([]);

        self::assertEquals(new Config(), $config);
        self::assertSame(Normalizer::DEFAULT_TRACKING_PARAMETERS, $config->trackingParameters);
        self::assertSame(5, $config->maxRedirects);
        self::assertSame(5.0, $config->httpTimeout);
    }

    public function testShippedLaravelConfigFileIsValid(): void
    {
        $file = dirname(__DIR__, 3) . '/config/urlkit.php';
        if (!function_exists('env')) {
            self::markTestSkipped('The Laravel env() helper is not loaded.');
        }

        $options = require $file;
        self::assertIsArray($options);

        $config = Config::fromArray($options);
        self::assertEquals(
            new SecurityPolicy(),
            $config->securityPolicy,
            'The published security block equals the strict defaults.',
        );
    }

    public function testAllOptions(): void
    {
        $config = Config::fromArray([
            'tracking_parameters' => 'ref, aff_*',
            'public_suffix_list' => '/tmp/psl.dat',
            'signing_key' => str_repeat('k', 32),
            'previous_signing_keys' => [str_repeat('o', 32)],
            'asset_url' => 'https://assets.example.com',
            'cdn_url' => 'https://cdn.example.com',
            'storage_url' => 'https://files.example.com',
            'public_path' => '/var/www/public',
            'asset_directories' => ['image' => 'img'],
            'max_redirects' => '3',
            'http_timeout' => '2.5',
            'security' => [
                'allowed_schemes' => ['https'],
                'allow_relative' => true,
                'allow_credentials' => true,
                'allow_private_networks' => true,
                'allow_ip_addresses' => false,
                'allow_ambiguous_hosts' => true,
                'allow_unicode_hosts' => false,
                'allowed_ports' => [443],
                'allowed_hosts' => ['example.com', '*.example.com'],
                'blocked_hosts' => '10.0.0.0/8',
                'max_length' => '2048',
                'reject_encoded_control_characters' => false,
            ],
        ]);

        self::assertSame(['ref', 'aff_*'], $config->trackingParameters, 'Comma-separated strings become lists.');
        self::assertSame('/tmp/psl.dat', $config->publicSuffixList);
        self::assertSame(str_repeat('k', 32), $config->signingKey);
        self::assertSame([str_repeat('o', 32)], $config->previousSigningKeys);
        self::assertSame('https://assets.example.com', $config->assetUrl);
        self::assertSame('https://cdn.example.com', $config->cdnUrl);
        self::assertSame('https://files.example.com', $config->storageUrl);
        self::assertSame('/var/www/public', $config->publicPath);
        self::assertSame(['image' => 'img'], $config->assetDirectories);
        self::assertSame(3, $config->maxRedirects);
        self::assertSame(2.5, $config->httpTimeout);

        $policy = $config->securityPolicy;
        self::assertSame(['https'], $policy->allowedSchemes);
        self::assertTrue($policy->allowRelative);
        self::assertTrue($policy->allowCredentials);
        self::assertTrue($policy->allowPrivateNetworks);
        self::assertFalse($policy->allowIPAddresses);
        self::assertTrue($policy->allowAmbiguousHosts);
        self::assertFalse($policy->allowUnicodeHosts);
        self::assertSame([443], $policy->allowedPorts);
        self::assertSame(['example.com', '*.example.com'], $policy->allowedHosts);
        self::assertSame(['10.0.0.0/8'], $policy->blockedHosts);
        self::assertSame(2048, $policy->maxLength);
        self::assertFalse($policy->rejectEncodedControlCharacters);
    }

    public function testEmptyStringsAndNullsMeanUnset(): void
    {
        $config = Config::fromArray(
            [
                'signing_key' => '',
                'cdn_url' => null,
                'previous_signing_keys' => '',
                'security' => ['allowed_hosts' => null],
            ],
        );

        self::assertNull($config->signingKey);
        self::assertNull($config->cdnUrl);
        self::assertSame([], $config->previousSigningKeys);
        self::assertNull($config->securityPolicy->allowedHosts, 'null allows any host.');
    }

    public function testEmptyAllowedHostsListAllowsNoHost(): void
    {
        self::assertSame([], SecurityPolicy::fromArray(['allowed_hosts' => []])->allowedHosts);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'unknown key (typo)' => [['signing_kye' => 'x']];
        yield 'unknown security key' => [['security' => ['allow_privat_networks' => true]]];
        yield 'string expected' => [['cdn_url' => 123]];
        yield 'bool expected' => [['security' => ['allow_relative' => 'yes']]];
        yield 'int expected' => [['max_redirects' => 'many']];
        yield 'number expected' => [['http_timeout' => 'fast']];
        yield 'array expected' => [['security' => 'strict']];
        yield 'string list expected' => [['tracking_parameters' => [1, 2]]];
        yield 'int list expected' => [['security' => ['allowed_ports' => ['443']]]];
        yield 'string map expected' => [['asset_directories' => ['image' => 1]]];
        // A scalar where a list or map belongs must throw, never loosen the policy.
        yield 'string list expected, scalar given' => [['security' => ['allowed_schemes' => 1]]];
        yield 'int list expected, scalar given' => [['security' => ['allowed_ports' => 443]]];
        yield 'int list expected, string given' => [['security' => ['allowed_ports' => '443']]];
        yield 'string map expected, scalar given' => [['asset_directories' => 'img']];
        yield 'invalid host pattern' => [['security' => ['allowed_hosts' => ['not a host']]]];
        yield 'invalid port' => [['security' => ['allowed_ports' => [70000]]]];
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsThrow(array $options): void
    {
        $this->expectException(URLException::class);

        Config::fromArray($options);
    }
}
