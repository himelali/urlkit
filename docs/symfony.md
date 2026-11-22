# Symfony

The core of Himelali URLKit is framework-independent. For Symfony, `SymfonyURLResolver` reads
request URLs from the `RequestStack` (requires `symfony/http-foundation`, which every Symfony
application has). Symfony 6.4, 7.4 and 8 are tested in CI.

```bash
composer require himelali/urlkit
```

## Wiring

Register the resolver and point the static API at it:

```yaml
# config/services.yaml
services:
    Himelali\URLKit\Integrations\Symfony\SymfonyURLResolver:
        arguments: ['@request_stack']

    Himelali\URLKit\Support\Config:
        factory: ['Himelali\URLKit\Support\Config', 'fromArray']
        arguments:
            - signing_key: '%env(default::URLKIT_SIGNING_KEY)%'
              security:
                  allowed_schemes: ['http', 'https']

    Himelali\URLKit\Support\Services:
        factory: ['Himelali\URLKit\Support\Services', 'create']
        arguments: ['@Himelali\URLKit\Support\Config', '@Himelali\URLKit\Integrations\Symfony\SymfonyURLResolver']
```

<!-- no-test -->
```php
// src/EventSubscriber/URLKitSubscriber.php
use Himelali\URLKit\Support\Services;
use Himelali\URLKit\UrlKit;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class URLKitSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Services $services) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 255]];
    }

    public function onRequest(RequestEvent $event): void
    {
        UrlKit::useServices($this->services);
    }
}
```

`Config::fromArray()` takes the same snake_case options as the Laravel config file and validates
them: unknown keys and wrong types throw.

## Behavior

<!-- no-test -->
```php
UrlKit::current(); // scheme, host, port, base URL and path, without the query
UrlKit::full();    // the request URI exactly as received (query order is kept)
UrlKit::root();    // scheme, host, port and base URL, e.g. "https://example.com/app/index.php"
UrlKit::previous(); // the Referer when it is a valid http(s) URL, else null
```

- Symfony's trusted proxies and trusted hosts apply.
- For an untrusted Host, Symfony throws `SuspiciousOperationException` on the first `getHost()`
  call and returns `""` afterwards. The resolver treats both as untrusted and returns `null` on
  every call, never a host-less URL.
- `Request::getUri()` is not used, because it re-orders the query string.
- Without a current request (console commands) every method returns `null`.
