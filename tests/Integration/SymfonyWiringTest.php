<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Integration;

use Himelali\URLKit\Exceptions\URLException;
use Himelali\URLKit\Integrations\Symfony\SymfonyURLResolver;
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Executes the wiring documented in docs/symfony.md: the services.yaml block is loaded into a real
 * Symfony container and the event subscriber block is compiled from the document itself, so the
 * documentation cannot drift from working code.
 */
final class SymfonyWiringTest extends TestCase
{
    private const SUBSCRIBER = 'URLKitSubscriber';
    private const KEY = 'symfony-signing-key-0123456789-abcdefghijklmnopqrstuvwxyz';

    private ?string $yamlFile = null;

    protected function tearDown(): void
    {
        UrlKit::useServices(null);
        unset($_ENV['URLKIT_SIGNING_KEY'], $_SERVER['URLKIT_SIGNING_KEY']);
        if ($this->yamlFile !== null && is_file($this->yamlFile)) {
            unlink($this->yamlFile);
        }
    }

    public function testDocumentedWiringServesTheCurrentRequest(): void
    {
        $_ENV['URLKIT_SIGNING_KEY'] = self::KEY;
        [$container, $stack] = $this->container();

        $services = $container->get(Services::class);
        self::assertInstanceOf(Services::class, $services);
        self::assertInstanceOf(SymfonyURLResolver::class, $services->resolver);

        $request = Request::create(
            'https://shop.example.com/products?b=2&a=1',
            server: ['HTTP_REFERER' => 'https://www.google.com/'],
        );
        $stack->push($request);
        $this->dispatchRequest($container, $request);

        self::assertSame($services, UrlKit::services());
        self::assertSame('https://shop.example.com/products', UrlKit::current());
        self::assertSame('https://shop.example.com/products?b=2&a=1', UrlKit::full());
        self::assertSame('https://shop.example.com', UrlKit::root());
        self::assertSame('https://www.google.com/', UrlKit::previous());

        // The signing key reached Config::fromArray() through the %env()% placeholder.
        self::assertTrue(UrlKit::verifySignature(UrlKit::generateSignedURL('https://shop.example.com/download')));
    }

    public function testMissingSigningKeyEnvVarDisablesSigning(): void
    {
        [$container, $stack] = $this->container();
        $request = Request::create('https://shop.example.com/');
        $stack->push($request);
        $this->dispatchRequest($container, $request);

        $this->expectException(URLException::class);
        UrlKit::generateSignedURL('https://shop.example.com/download');
    }

    public function testSubscriberRunsEarlyOnKernelRequest(): void
    {
        $this->defineSubscriber();
        $subscriber = self::SUBSCRIBER;
        self::assertTrue(is_subclass_of($subscriber, EventSubscriberInterface::class));

        self::assertSame([KernelEvents::REQUEST => ['onRequest', 255]], $subscriber::getSubscribedEvents());
    }

    /**
     * @return array{ContainerBuilder, RequestStack}
     */
    private function container(): array
    {
        $this->defineSubscriber();

        $this->yamlFile = (string) tempnam(sys_get_temp_dir(), 'urlkit-services-');
        file_put_contents($this->yamlFile, self::block('yaml', 'services:'));

        $container = new ContainerBuilder();
        $container->register('request_stack', RequestStack::class)->setSynthetic(true)->setPublic(true);
        (new YamlFileLoader($container, new FileLocator(dirname($this->yamlFile))))->load(basename($this->yamlFile));
        $container->getDefinition(Services::class)->setPublic(true);
        $container->register(self::SUBSCRIBER, self::SUBSCRIBER)->setAutowired(true)->setPublic(true);
        $container->compile(true);

        $stack = new RequestStack();
        $container->set('request_stack', $stack);

        return [$container, $stack];
    }

    private function dispatchRequest(ContainerBuilder $container, Request $request): void
    {
        $subscriber = $container->get(self::SUBSCRIBER);
        self::assertInstanceOf(EventSubscriberInterface::class, $subscriber);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $dispatcher->dispatch(
            new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST),
            KernelEvents::REQUEST,
        );
    }

    private function defineSubscriber(): void
    {
        if (!class_exists(self::SUBSCRIBER, false)) {
            eval(self::block('php', 'final class ' . self::SUBSCRIBER));
        }
    }

    /**
     * The first fenced block of $language in docs/symfony.md that contains $marker.
     */
    private static function block(string $language, string $marker): string
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/symfony.md');
        preg_match_all('/^```' . $language . '\n(.*?)^```/ms', $text, $m);

        foreach ($m[1] as $code) {
            if (str_contains($code, $marker)) {
                return $code;
            }
        }

        self::fail(sprintf('docs/symfony.md has no %s block containing "%s".', $language, $marker));
    }
}
