# Helpers: slugs, SEO, assets and protocol links

## Slugs

```php
UrlKit::slug('Crème Brûlée à la Française!');  // => 'creme-brulee-a-la-francaise'
UrlKit::slugify('Straße Größe', '_');         // => 'strasse_grosse'
UrlKit::sanitize('ঢাকা শহর!');                 // => 'ঢাকা-শহর'
UrlKit::transliterate('Ærøskøbing');           // => 'AEroskobing'
UrlKit::unslug('hello-big-world');             // => 'hello big world'
UrlKit::slugToTitle('hello-big-world');        // => 'Hello Big World'
UrlKit::isSlug('hello-world-2');               // => true
UrlKit::isSlug('Hello World');                 // => false
```

With `ext-intl`:

<!-- requires: intl -->
```php
UrlKit::slug('Москва'); // => 'moskva'
```

- `slug()` (alias `slugify()`) gives a lowercase ASCII slug. With `ext-intl`, other scripts are
  romanized (`Any-Latin; Latin-ASCII`); without it, a built-in map covers Latin letters with
  diacritics and other characters are dropped, so `UrlKit::slug('Москва')` gives `''`. Check for an
  empty slug when input may be non-Latin.
- `sanitize()` keeps letters of every script, for IRI paths.
- The separator is used literally; it cannot contain letters or digits.

## SEO and tracking

```php
UrlKit::canonicalUrl('HTTPS://Example.com:443/a?id=1&utm_source=x#frag'); // => 'https://example.com/a?id=1'
UrlKit::canonicalUrl();                       // => 'https://example.com/products?page=2'
UrlKit::canonicalUrl('/pricing');             // => 'https://example.com/pricing'
UrlKit::openGraphUrl('https://example.com/a#x'); // => 'https://example.com/a'
```

`canonicalUrl()` defaults to the current request and resolves relative input against the
application root. `openGraphUrl()` also requires http or https.

### Localized URLs

```php
UrlKit::alternateUrl('https://example.com/en/about', 'bn', 'path', ['en', 'bn']); // => 'https://example.com/bn/about'
UrlKit::alternateUrl('https://example.com/about', 'pt-BR', 'query');             // => 'https://example.com/about?lang=pt-BR'
UrlKit::alternateUrl('https://www.example.com/about', 'de', 'subdomain');       // => 'https://de.example.com/about'

UrlKit::hreflang('https://example.com/en/about', ['en', 'bn', 'pt_BR'], 'path', 'en'); // => ['en' => 'https://example.com/en/about', 'bn' => 'https://example.com/bn/about', 'pt-BR' => 'https://example.com/pt_BR/about', 'x-default' => 'https://example.com/en/about']
```

Strategies:

- `path` prefixes the path, replacing a first segment that is one of `$locales`;
- `query` sets `?lang=` (the parameter name is configurable);
- `subdomain` replaces a first label that is `www` or one of `$locales`.

### Campaign tracking

```php
$url = UrlKit::addUTM('https://example.com/sale', source: 'newsletter', medium: 'email', campaign: 'spring');

$url;                   // => 'https://example.com/sale?utm_source=newsletter&utm_medium=email&utm_campaign=spring'
UrlKit::getUTM($url);      // => ['source' => 'newsletter', 'medium' => 'email', 'campaign' => 'spring']
UrlKit::removeUTM($url);   // => 'https://example.com/sale'
UrlKit::getTracking('https://example.com/?id=1&gclid=abc&fbclid=x'); // => ['gclid' => 'abc', 'fbclid' => 'x']
UrlKit::stripTracking('https://example.com/?id=1&gclid=abc');       // => 'https://example.com/?id=1'
UrlKit::addTracking('https://example.com/', ['ref' => 'partner']);   // => 'https://example.com/?ref=partner'
```

## Assets

Asset URLs use, in order of preference: `Config::$cdnUrl` (for `cdn()`), `Config::$assetUrl`, then
the application root.

```php
UrlKit::asset('css/app.css');           // => 'https://example.com/css/app.css'
UrlKit::asset('/js/app.js?v=2');        // => 'https://example.com/js/app.js?v=2'
UrlKit::asset('my file.pdf');           // => 'https://example.com/my%20file.pdf'
UrlKit::asset('https://cdn.other.net/lib.js'); // => 'https://cdn.other.net/lib.js'
UrlKit::secureAsset('img/logo.png');    // => 'https://example.com/img/logo.png'
UrlKit::image('logo.png');              // => 'https://example.com/images/logo.png'
UrlKit::media('intro.mp4');             // => 'https://example.com/media/intro.mp4'
UrlKit::file('terms.pdf');              // => 'https://example.com/files/terms.pdf'
UrlKit::storage('avatars/1.jpg');       // => 'https://example.com/storage/avatars/1.jpg'
UrlKit::public('robots.txt');           // => 'https://example.com/robots.txt'
UrlKit::cdn('lib.js');                  // => 'https://example.com/lib.js'
UrlKit::versioned('css/app.css', '3.1'); // => 'https://example.com/css/app.css?v=3.1'
UrlKit::withCacheBuster('https://example.com/app.js', 42); // => 'https://example.com/app.js?v=42'
```

- `versioned()` without a version uses the file's modification time, which needs
  `Config::$publicPath`. Paths that resolve outside the public directory are rejected.
- `storage()` defaults to `<asset base>/storage`, Laravel's public disk.
- `public()` always uses the application root.
- The `image`, `media` and `file` directories are configurable with `Config::$assetDirectories`.

## Protocol links

```php
UrlKit::mailto('hello@example.com', 'Hi there!', "Line 1\nLine 2"); // => 'mailto:hello@example.com?subject=Hi%20there%21&body=Line%201%0D%0ALine%202'
UrlKit::mailto(['a@example.com', 'b@example.com'], cc: 'c@example.com'); // => 'mailto:a@example.com,b@example.com?cc=c%40example.com'
UrlKit::tel('+1 (555) 123-4567');              // => 'tel:+15551234567'
UrlKit::tel('+15551234567', '89');             // => 'tel:+15551234567;ext=89'
UrlKit::sms('+15551234567', 'On my way');      // => 'sms:+15551234567?body=On%20my%20way'
UrlKit::whatsapp('+880 1712-345678', 'Hello'); // => 'https://wa.me/8801712345678?text=Hello'
UrlKit::telegram('@example_bot');              // => 'https://t.me/example_bot'
UrlKit::ftp('files.example.com', 'pub/a b.txt'); // => 'ftp://files.example.com/pub/a%20b.txt'
UrlKit::websocket('example.com:8080', 'chat');   // => 'ws://example.com:8080/chat'
UrlKit::websocket('https://example.com', 'live'); // => 'wss://example.com/live'
UrlKit::secureWebsocket('example.com', 'live');   // => 'wss://example.com/live'
UrlKit::deepLink('myapp', 'product/42', ['ref' => 'mail']); // => 'myapp://product/42?ref=mail'
UrlKit::mailto("evil@example.com\r\nBcc: x@example.com"); // throws URLException
UrlKit::deepLink('javascript', 'alert(1)');               // throws InvalidSchemeException
```

All input is validated: e-mail addresses (quoted local parts are refused), phone numbers, Telegram
usernames, WebSocket hosts, and deep-link schemes. `deepLink()` refuses dangerous schemes
(`javascript`, `data`, `file`, `ms-msdt`, …); a denylist is never complete, so check
user-supplied schemes against your own allowlist.
