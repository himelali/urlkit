<?php

declare(strict_types=1);

namespace Himelali\URLKit\Support;

use Himelali\URLKit\Contracts\URLResolverInterface;
use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Native\NativeDNSResolver;
use Himelali\URLKit\Integrations\Native\NativeURLResolver;
use Himelali\URLKit\Managers\AssetManager;
use Himelali\URLKit\Managers\Builder;
use Himelali\URLKit\Managers\ComparisonManager;
use Himelali\URLKit\Managers\DomainManager;
use Himelali\URLKit\Managers\Encoder;
use Himelali\URLKit\Managers\ExtractionManager;
use Himelali\URLKit\Managers\NetworkManager;
use Himelali\URLKit\Managers\Normalizer;
use Himelali\URLKit\Managers\PathManager;
use Himelali\URLKit\Managers\ProtocolManager;
use Himelali\URLKit\Managers\QueryManager;
use Himelali\URLKit\Managers\SecurityManager;
use Himelali\URLKit\Managers\SignatureManager;
use Himelali\URLKit\Managers\SlugManager;
use Himelali\URLKit\Managers\TemplateManager;
use Himelali\URLKit\Managers\TrackingManager;
use Himelali\URLKit\Managers\Validator;

/**
 * Immutable set of services shared by the static UrlKit class, the fluent UrlKitBuilder and
 * UrlKitCollection.
 *
 * All APIs call these same instances, so they cannot drift apart. Expensive state (the parsed
 * Public Suffix List) is created once per Services instance.
 */
final readonly class Services
{
    public function __construct(
        public Encoder $encoder,
        public Builder $builder,
        public Normalizer $normalizer,
        public Validator $validator,
        public QueryManager $queries,
        public PathManager $paths,
        public DomainManager $domains,
        public ComparisonManager $comparison,
        public SecurityManager $security,
        public TemplateManager $templates,
        public SlugManager $slugs,
        public SignatureManager $signatures,
        public AssetManager $assets,
        public ProtocolManager $protocols,
        public TrackingManager $tracking,
        public ExtractionManager $extraction,
        public NetworkManager $network,
        public URLResolverInterface $resolver,
    ) {
    }

    /**
     * Wires the default services. Without a resolver, NativeURLResolver reads $_SERVER.
     */
    public static function create(?Config $config = null, ?URLResolverInterface $resolver = null): self
    {
        $config ??= new Config();
        $encoder = new Encoder();
        $builder = new Builder($encoder);
        $domains = new DomainManager(new PublicSuffixList($config->publicSuffixList));
        $normalizer = new Normalizer($encoder, $config->trackingParameters);
        $security = new SecurityManager(
            $config->securityPolicy,
            $config->dnsResolver ?? new NativeDNSResolver(),
            $domains,
        );

        return new self(
            encoder: $encoder,
            builder: $builder,
            normalizer: $normalizer,
            validator: new Validator($domains),
            queries: new QueryManager(),
            paths: new PathManager($encoder),
            domains: $domains,
            comparison: new ComparisonManager($normalizer),
            security: $security,
            templates: new TemplateManager(),
            slugs: new SlugManager(),
            signatures: new SignatureManager(
                $config->signingKey,
                $config->previousSigningKeys,
                normalizer: $normalizer,
            ),
            assets: new AssetManager(
                $config->assetUrl,
                $config->cdnUrl,
                $config->storageUrl,
                $config->publicPath,
                $config->assetDirectories,
                $builder,
            ),
            protocols: new ProtocolManager($builder),
            tracking: new TrackingManager($normalizer, $builder),
            extraction: new ExtractionManager($domains),
            network: new NetworkManager(
                $security,
                $config->httpTransport,
                $builder,
                maxRedirects: $config->maxRedirects,
                timeout: $config->httpTimeout,
            ),
            resolver: $resolver ?? new NativeURLResolver(),
        );
    }

    public function withResolver(URLResolverInterface $resolver): self
    {
        return new self(
            encoder: $this->encoder,
            builder: $this->builder,
            normalizer: $this->normalizer,
            validator: $this->validator,
            queries: $this->queries,
            paths: $this->paths,
            domains: $this->domains,
            comparison: $this->comparison,
            security: $this->security,
            templates: $this->templates,
            slugs: $this->slugs,
            signatures: $this->signatures,
            assets: $this->assets,
            protocols: $this->protocols,
            tracking: $this->tracking,
            extraction: $this->extraction,
            network: $this->network,
            resolver: $resolver,
        );
    }

    /**
     * The application root from the resolver.
     *
     * @throws URLException when the resolver cannot provide one (e.g. in CLI without a configured root)
     */
    public function requireRoot(): string
    {
        return $this->resolver->root() ?? throw new URLException(
            'No application root URL is available. Configure one with'
            . ' UrlKit::setResolver(new NativeURLResolver(root: "https://example.com")) or pass a base URL.',
        );
    }
}
