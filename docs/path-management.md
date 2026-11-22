# Path management

## Reading

Segments are decoded and non-empty. Indexes are **1-based**, like Laravel's
`Request::segment()`; negative indexes count from the end.

```php
$url = 'https://example.com/blog/2026/my%20post.html';

UrlKit::segments($url);         // => ['blog', '2026', 'my post.html']
UrlKit::pathSegments($url);     // => ['blog', '2026', 'my post.html']
UrlKit::segment($url, 1);       // => 'blog'
UrlKit::segment($url, -1);      // => 'my post.html'
UrlKit::segment($url, 9, 'x');  // => 'x'
UrlKit::firstSegment($url);     // => 'blog'
UrlKit::lastSegment($url);      // => 'my post.html'
UrlKit::pathDepth($url);        // => 3
UrlKit::filename($url);         // => 'my post.html'
UrlKit::extension($url);        // => 'html'
UrlKit::directory($url);        // => '/blog/2026'
UrlKit::path($url);             // => '/blog/2026/my%20post.html'
```

A path ending with `/` has no file name. Dot-files have no extension:

```php
UrlKit::filename('https://example.com/docs/');   // => null
UrlKit::extension('https://example.com/.htaccess'); // => null
UrlKit::extension('https://example.com/a.tar.gz');  // => 'gz'
```

String tests use the decoded path:

```php
UrlKit::pathContains('https://example.com/my%20docs/a', 'my docs'); // => true
UrlKit::pathStartsWith('https://example.com/api/v1', '/api');      // => true
UrlKit::pathEndsWith('https://example.com/a/b.pdf', '.pdf');       // => true
```

## Changing

Text is encoded where needed, and parts are joined with exactly one `/`:

```php
UrlKit::appendPath('https://example.com/api/', '/users', 'my file');  // => 'https://example.com/api/users/my%20file'
UrlKit::addPath('https://example.com/api', 'v2');                    // => 'https://example.com/api/v2'
UrlKit::prependPath('https://example.com/users?x=1', 'v1');          // => 'https://example.com/v1/users?x=1'
UrlKit::removePath('https://example.com/api/v1/users', 'v1');        // => 'https://example.com/api/users'
UrlKit::removePath('https://example.com/api/v1/users', 'api/v1');    // => 'https://example.com/users'
UrlKit::removePath('https://example.com/a/b/c', -1);                 // => 'https://example.com/a/b'
UrlKit::replacePath('https://example.com/api/v1/users', 'v1', 'v2'); // => 'https://example.com/api/v2/users'
UrlKit::trimPath('https://example.com/a/b/');                        // => 'https://example.com/a/b'
UrlKit::addTrailingSlash('https://example.com/a');                   // => 'https://example.com/a/'
UrlKit::removeTrailingSlash('https://example.com/a/');               // => 'https://example.com/a'
UrlKit::addLeadingSlash('docs/intro');                               // => '/docs/intro'
UrlKit::removeLeadingSlash('/docs/intro');                           // => 'docs/intro'
```

`removePath()` and `replacePath()` match **whole segments**: `v1` never matches `v10`. A URL with
a host always keeps its leading slash (RFC 3986 section 3.3), so `removeLeadingSlash()` and
`trimPath()` only remove it from relative references.

## Normalizing

```php
UrlKit::removeDotSegments('https://example.com/a/b/../c/./d');   // => 'https://example.com/a/c/d'
UrlKit::normalizePath('https://example.com/a/b/%2E%2E/%7Ec');    // => 'https://example.com/a/~c'
UrlKit::normalizePath('../relative/./path');                     // => '../relative/./path'
UrlKit::cleanPath('https://example.com//a//b/./c/');             // => 'https://example.com/a/b/c'
```

- `normalizePath()` is RFC-safe. It first normalizes percent-escapes (so `%2E` becomes `.`), then
  removes dot segments. On relative paths it leaves dot segments alone, because there they change
  the meaning.
- `cleanPath()` is opinionated. It also collapses duplicate slashes and removes the trailing slash,
  which some servers treat as a different resource.

## The URLPath value object

`UrlKit::parse($url)->toPath()` returns an immutable `URLPath`:

```php
$path = URLPath::fromSegments(['docs', 'a/b', 'my page'], leadingSlash: true, trailingSlash: true);

$path->value();       // => '/docs/a%2Fb/my%20page/'
$path->segments();    // => ['docs', 'a/b', 'my page']
$path->withoutTrailingSlash()->append('x')->value(); // => '/docs/a%2Fb/my%20page/x'
```
