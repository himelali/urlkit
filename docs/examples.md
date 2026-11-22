# Examples

Practical recipes. Each one runs in the [documented environment](quick-start.md#the-example-environment).

## Pagination links

```php
$current = UrlKit::full(); // https://example.com/products?page=2

UrlKit::setQuery($current, 'page', 3);    // => 'https://example.com/products?page=3'
UrlKit::removeQuery($current, 'page');    // => 'https://example.com/products'
UrlKit::make($current)->setQuery('page', 1)->setQuery('sort', 'price')->toString(); // => 'https://example.com/products?page=1&sort=price'
```

## Safe "return to" after login

```php
function returnTo(?string $next): string
{
    return UrlKit::safeRedirect($next ?? '/', '/dashboard');
}

returnTo('/orders/42');                   // => '/orders/42'
returnTo('https://example.com/settings'); // => 'https://example.com/settings'
returnTo('//evil.com/phish');             // => '/dashboard'
returnTo('https://example.com@evil.com/'); // => '/dashboard'
returnTo(null);                           // => '/'
```

## Rendering user-supplied links

```php
function profileLink(string $input): string
{
    $href = UrlKit::sanitizeURL($input, '#');

    return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '" rel="nofollow ugc">website</a>';
}

profileLink('https://alice.example.org/'); // => '<a href="https://alice.example.org/" rel="nofollow ugc">website</a>'
profileLink("javascript:alert('x')");      // => '<a href="#" rel="nofollow ugc">website</a>'
```

## Webhook URLs supplied by users (SSRF)

```php
function validateWebhook(string $url): ?string
{
    $result = UrlKit::checkResolved($url, SecurityPolicy::forOutboundRequests());

    return $result->isSafe() ? null : implode('; ', $result->reasons());
}

validateWebhook('https://api.example.com/hook');       // => null
validateWebhook('http://169.254.169.254/latest/');     // => 'the host is a private, loopback, link-local or otherwise non-public address'
validateWebhook('https://hooks.example.com/');         // => 'the host resolves to a private, loopback, link-local or otherwise non-public address'
validateWebhook('https://api.example.com:6379/');      // => 'the port is not allowed'
```

Then deliver the webhook through a client pinned to `resolvedAddresses()`, as described in
[security](security.md#ssrf-what-urlkit-can-and-cannot-do).

## Expiring download links

```php
$link = UrlKit::temporary('https://example.com/invoices/2026-11.pdf', 600, ['user' => 42]);

UrlKit::verifySignature($link);                                 // => true
UrlKit::verifySignature(str_replace('user=42', 'user=7', $link)); // => false
```

## Canonical and alternate links for a page

```php
$canonical = UrlKit::canonicalUrl('https://example.com/en/pricing?utm_source=ad#plans');

$canonical; // => 'https://example.com/en/pricing'
UrlKit::hreflang($canonical, ['en', 'de'], 'path', 'en'); // => ['en' => 'https://example.com/en/pricing', 'de' => 'https://example.com/de/pricing', 'x-default' => 'https://example.com/en/pricing']
```

## API clients from templates

```php
$users = UrlKit::compile('https://api.example.com/v1/users{/id}{?fields,limit}');

$users->expand(['limit' => 50]);                // => 'https://api.example.com/v1/users?limit=50'
$users->expand(['id' => 7, 'fields' => 'name']); // => 'https://api.example.com/v1/users/7?fields=name'
```

## Cleaning a list of URLs

```php
$urls = UrlKit::extract('Links: https://Example.com/a?utm_source=x, https://example.com/a, https://blog.example.org/');

$urls->map(fn (UrlKitBuilder $url): string => UrlKit::canonicalize($url))->unique()->toArray(); // => ['https://example.com/a', 'https://blog.example.org/']
```

## Comparing URLs from different sources

```php
UrlKit::equivalent('HTTPS://Example.com:443/a/./b', 'https://example.com/a/b'); // => true
UrlKit::diff('https://example.com/a?page=1', 'https://example.com/a?page=2&sort=asc')['parameters']; // => ['added' => ['sort' => 'asc'], 'removed' => [], 'changed' => ['page' => ['from' => '1', 'to' => '2']]]
```
