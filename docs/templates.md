# Templates

URLKit implements [RFC 6570 URI Templates](https://www.rfc-editor.org/rfc/rfc6570) completely
(levels 1 to 4). It is verified against every example in the RFC.

## Expanding

```php
UrlKit::expand('https://api.example.com/users/{id}', ['id' => 42]);           // => 'https://api.example.com/users/42'
UrlKit::expand('/search{?q,page,sort}', ['q' => 'php url', 'page' => 2]);    // => '/search?q=php%20url&page=2'
UrlKit::expand('/files{/path*}', ['path' => ['docs', 'a b']]);               // => '/files/docs/a%20b'
UrlKit::expand('{+base}/index', ['base' => 'https://example.com/app']);      // => 'https://example.com/app/index'
UrlKit::expand('/tags{?tags*}', ['tags' => ['a', 'b']]);                     // => '/tags?tags=a&tags=b'
UrlKit::expand('/filter{?keys*}', ['keys' => ['color' => 'red', 'size' => 'm']]); // => '/filter?color=red&size=m'
UrlKit::expand('/user/{name:3}', ['name' => 'alexander']);                   // => '/user/ale'
```

| Expression | Meaning |
|---|---|
| `{var}` | simple; reserved characters are encoded |
| `{+var}` | reserved; `/`, `?`, `#` and friends are kept |
| `{#var}` | fragment |
| `{.var}`, `{/var}`, `{;var}` | label, path segment, path parameter |
| `{?var}`, `{&var}` | query, query continuation |
| `{var:3}` | the first 3 characters |
| `{var*}` | explode a list or map |

Values may be strings, integers, floats, booleans (`1`/`0`), `Stringable`s, backed enums and arrays
of those. `null` and empty arrays are undefined.

## Missing variables

`expand()` follows the RFC: undefined variables disappear. `fill()` is strict:

```php
UrlKit::expand('/users/{id}{?page}', ['id' => 7]);           // => '/users/7'
UrlKit::fill('/users/{id}{?page}', ['id' => 7, 'page' => 2]); // => '/users/7?page=2'
UrlKit::fill('/users/{id}{?page}', ['id' => 7]);             // throws URLException
```

## Compiling once

```php
$template = UrlKit::compile('https://api.example.com/{version}/users/{id}{?fields}');

$template->expand(['version' => 'v2', 'id' => 1]);                    // => 'https://api.example.com/v2/users/1'
$template->expand(['version' => 'v2', 'id' => 2, 'fields' => 'name']); // => 'https://api.example.com/v2/users/2?fields=name'
$template->variables();                                               // => ['version', 'id', 'fields']
UrlKit::template('/a/{b}')->toString();                                  // => '/a/{b}'
```

`UrlKit::template()` is an alias of `UrlKit::compile()`. Malformed templates throw when compiled:

```php
UrlKit::compile('/users/{id');  // throws URLException
UrlKit::compile('/users/{=id}'); // throws URLException
```

## Inspecting

```php
UrlKit::extractPlaceholders('/users/{id}{?page,sort}'); // => ['id', 'page', 'sort']
UrlKit::hasPlaceholder('/users/{id}');                  // => true
UrlKit::hasPlaceholder('/users/{id}', 'page');          // => false
```

## Colon placeholders

`interpolate()` fills `:name` placeholders, the style used by many routers. Each value is encoded
as a single path segment, and every placeholder must have a value:

```php
UrlKit::interpolate('/users/:id/posts/:slug', ['id' => 42, 'slug' => 'hello world']); // => '/users/42/posts/hello%20world'
UrlKit::interpolate('/files/:name', ['name' => 'a/b']);                               // => '/files/a%2Fb'
UrlKit::interpolate('https://api.example.com:8443/:resource', ['resource' => 'users']); // => 'https://api.example.com:8443/users'
UrlKit::interpolate('/users/:id', []);                                                // throws URLException
```

The scheme and authority are never interpreted, so `https:`, `mailto:` and `:8443` are not
placeholders.

## Fluent

```php
UrlKitBuilder::template('https://api.example.com/users/{id}{?page}', ['id' => 7, 'page' => 2])
    ->setQuery('sort', 'name')
    ->toString(); // => 'https://api.example.com/users/7?page=2&sort=name'
```
