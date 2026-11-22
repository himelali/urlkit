# Fluent API reference

`Himelali\URLKit\UrlKitBuilder` is an immutable, fluent URL builder. Every transformation returns a
**new** instance; the original never changes. It uses the same services as the
[static API](static-api.md), so both always agree.

```php
$url = UrlKitBuilder::make('https://example.com/products?page=1&sort=latest')
    ->withHost('shop.example.com')
    ->withPath('/api/v1/products')
    ->addQuery('category', 'electronics')
    ->setQuery('page', 2)
    ->withoutQuery(['sort'])
    ->withFragment('featured')
    ->normalize()
    ->toString();

$url; // => 'https://shop.example.com/api/v1/products?page=2&category=electronics#featured'

$original = UrlKitBuilder::make('https://example.com?page=1');
$modified = $original->setQuery('page', 2);
$original->toString(); // => 'https://example.com?page=1'
$modified->toString(); // => 'https://example.com?page=2'
```

## Factories

| Method | Description |
|---|---|
| `UrlKitBuilder::make($url = '')` | From a string; throws `InvalidURLException` when invalid. Same as `UrlKit::make()` |
| `UrlKitBuilder::from($value)` | From a string, `URLComponents`, another builder, or an array of parts (see `UrlKit::build()`) |
| `UrlKitBuilder::parse($url)` | Like `make()`, but `null` for an invalid URL |
| `UrlKitBuilder::template($template, $variables)` | Expand an [RFC 6570 template](templates.md) and wrap the result |

```php
UrlKitBuilder::from(['scheme' => 'https', 'host' => 'example.com', 'path' => ['docs', 'my page']])->toString(); // => 'https://example.com/docs/my%20page'
UrlKitBuilder::parse('https://exa mple.com');                                       // => null
UrlKitBuilder::template('https://api.example.com/users/{id}', ['id' => 7])->path(); // => '/users/7'
```

## Export

| Method | Returns |
|---|---|
| `toString()`, `value()`, `(string)` | The URL |
| `jsonSerialize()` | The URL (so `json_encode($builder)` gives a JSON string) |
| `toArray()`, `toJson()` | Components keyed like `parse_url()` |
| `toCanonical($sortQuery = false)` | The canonical URL string |
| `toComponents()` | The `URLComponents` value object |
| `toQueryArray()`, `toPathSegments()` | Decoded query parameters / path segments |

```php
$b = UrlKitBuilder::make('HTTPS://Example.com:443/a/./b?utm_source=x&page=2#top');

$b->toCanonical();     // => 'https://example.com/a/b?page=2'
$b->toQueryArray();    // => ['utm_source' => 'x', 'page' => '2']
$b->toPathSegments();  // => ['a', '.', 'b']
$b->toArray()['port']; // => 443
json_encode(UrlKitBuilder::make('https://example.com/'));  // => '"https:\/\/example.com\/"'
UrlKitBuilder::make('https://example.com/a')->toJson();     // => '{"scheme":"https","user":null,"pass":null,"host":"example.com","port":null,"path":"/a","query":null,"fragment":null}'
UrlKitBuilder::make('https://example.com/a')->value();      // => 'https://example.com/a'
UrlKitBuilder::make('https://example.com/a')->toComponents()->path(); // => '/a'
```

## Getters

`scheme()`, `host()`, `port($effective = false)`, `path()`, `query()`, `fragment()`, `username()`,
`password()`, `authority()` return components as written. Plus:

| Method | Returns |
|---|---|
| `hostname()` | Normalized hostname |
| `origin()` | Normalized origin, or `null` |
| `domain()` | Registrable domain |
| `pathSegments()`, `segments()`, `segment($index, $default)` | Decoded segments (1-based, negative from the end) |
| `filename()`, `extension()` | From the last path segment |
| `queryParameters()` | Decoded query parameters |

```php
$b = UrlKitBuilder::make('https://john@Shop.Example.co.uk:8443/catalog/item.pdf?ref=mail#reviews');

$b->host();           // => 'Shop.Example.co.uk'
$b->hostname();       // => 'shop.example.co.uk'
$b->domain();         // => 'example.co.uk'
$b->origin();         // => 'https://shop.example.co.uk:8443'
$b->authority();      // => 'john@Shop.Example.co.uk:8443'
$b->username();       // => 'john'
$b->password();       // => null
$b->scheme();         // => 'https'
$b->port();           // => 8443
$b->path();           // => '/catalog/item.pdf'
$b->query();          // => 'ref=mail'
$b->fragment();       // => 'reviews'
$b->pathSegments();   // => ['catalog', 'item.pdf']
$b->segments();       // => ['catalog', 'item.pdf']
$b->segment(1);       // => 'catalog'
$b->filename();       // => 'item.pdf'
$b->extension();      // => 'pdf'
$b->queryParameters(); // => ['ref' => 'mail']
```

## Setters

`withScheme()`, `withHost()`, `withPort()`, `withoutPort()`, `withPath()`, `withQuery()`,
`withFragment()`, `withoutFragment()`, `withCredentials($username, $password = null)`,
`withoutCredentials()`. Plain text is encoded where needed.

```php
$b = UrlKitBuilder::make('https://example.com:8080/a?x=1#f');

$b->withScheme('http')->withoutPort()->toString();       // => 'http://example.com/a?x=1#f'
$b->withHost('shop.example.com')->withPort(9000)->toString(); // => 'https://shop.example.com:9000/a?x=1#f'
$b->withPath('my docs')->toString();                     // => 'https://example.com:8080/my%20docs?x=1#f'
$b->withQuery(['page' => 2])->withoutFragment()->toString(); // => 'https://example.com:8080/a?page=2'
$b->withFragment('part 2')->toString();                  // => 'https://example.com:8080/a?x=1#part%202'
$b->withCredentials('me@x.com', 'p@ss')->authority();    // => 'me%40x.com:p%40ss@example.com:8080'
$b->withCredentials('me')->withoutCredentials()->toString(); // => 'https://example.com:8080/a?x=1#f'
```

## Query

`addQuery()`, `setQuery()`, `mergeQuery()`, `updateQuery()`, `replaceQuery()`,
`withoutQuery($keys = null)` (no argument removes the whole query), `clearQuery()`,
`hasQuery($key = null)`, `getQuery()`, `getQueries()`, `queryKeys()`, `queryCount()`,
`queryString()`, `onlyQuery()`, `exceptQuery()`, `filterQuery()`, `sortQuery()`, `toggleQuery()`,
`renameQuery()`. The semantics are those of [query management](query-management.md).

```php
$b = UrlKitBuilder::make('https://example.com/p?page=1&sort=latest&tags[]=a');

$b->addQuery('q', 'x')->toString();              // => 'https://example.com/p?page=1&sort=latest&tags[]=a&q=x'
$b->setQuery('page', 2)->getQuery('page');       // => '2'
$b->mergeQuery(['tags' => [1 => 'b']])->getQuery('tags'); // => ['a', 'b']
$b->updateQuery(['page' => 5, 'new' => 1])->queryString(); // => 'page=5&sort=latest&tags[]=a'
$b->replaceQuery(['z' => 1])->toString();        // => 'https://example.com/p?z=1'
$b->withoutQuery(['sort', 'tags'])->toString();  // => 'https://example.com/p?page=1'
$b->withoutQuery()->toString();                  // => 'https://example.com/p'
$b->clearQuery()->hasQuery();                    // => false
$b->hasQuery('tags');                            // => true
$b->getQueries();                                // => ['page' => '1', 'sort' => 'latest', 'tags' => ['a']]
$b->queryKeys();                                 // => ['page', 'sort', 'tags']
$b->queryCount();                                // => 3
$b->onlyQuery(['sort'])->queryString();          // => 'sort=latest'
$b->exceptQuery(['page', 'sort'])->queryString(); // => 'tags[]=a'
$b->filterQuery(fn (mixed $value, string $key): bool => $key === 'page')->queryString(); // => 'page=1'
UrlKitBuilder::make('https://example.com/?b=2&a=1')->sortQuery()->queryString(); // => 'a=1&b=2'
$b->toggleQuery('sort')->queryString();          // => 'page=1&tags[]=a'
$b->renameQuery('sort', 'order')->queryString(); // => 'page=1&order=latest&tags[]=a'
```

## Path

`appendPath()`, `addPath()`, `prependPath()`, `removePath()`, `replacePath()`, `normalizePath()`,
`cleanPath()`, `trimPath()`, `encodePath()`, `decodePath()`, `addLeadingSlash()`,
`removeLeadingSlash()`, `addTrailingSlash()`, `removeTrailingSlash()`, `pathStartsWith()`,
`pathEndsWith()`, `pathContains()`, `pathDepth()`. See [path management](path-management.md).

```php
$b = UrlKitBuilder::make('https://example.com/api/v1/users/');

$b->appendPath('42', 'posts')->path();  // => '/api/v1/users/42/posts'
$b->addPath('42')->path();              // => '/api/v1/users/42'
$b->prependPath('en')->path();          // => '/en/api/v1/users/'
$b->removePath('v1')->path();           // => '/api/users/'
$b->replacePath('v1', 'v2')->path();    // => '/api/v2/users/'
$b->trimPath()->path();                 // => '/api/v1/users'
$b->removeTrailingSlash()->path();      // => '/api/v1/users'
$b->pathStartsWith('/api');             // => true
$b->pathEndsWith('users/');             // => true
$b->pathContains('v1/users');           // => true
$b->pathDepth();                        // => 3
UrlKitBuilder::make('https://example.com/a/./b/../%63')->normalizePath()->path(); // => '/a/c'
UrlKitBuilder::make('https://example.com//a//b/')->cleanPath()->path();          // => '/a/b'
UrlKitBuilder::make('https://example.com/my%20file')->decodePath();             // => '/my file'
UrlKitBuilder::make('https://example.com/a')->addTrailingSlash()->path();       // => '/a/'
UrlKitBuilder::make('a')->addLeadingSlash()->toString();                        // => '/a'
UrlKitBuilder::make('/a')->removeLeadingSlash()->toString();                    // => 'a'
UrlKitBuilder::make('https://example.com/')->withPath('a b')->encodePath()->path(); // => '/a%20b'
```

## Normalization

`normalize()`, `canonicalize($sortQuery = false)`, `lowercaseHost()`, `normalizeScheme()`,
`removeDefaultPort()`, `removeDuplicateSlashes()`, `removeDotSegments()`, `removeFragment()`,
`removeEmptyQuery()`, `removeEmptyParameters()`, `removeTrackingParameters($parameters = null)`,
`removeWWW()`, `addWWW()`, `normalizeEncoding()`. See [normalization](normalization.md).

```php
$b = UrlKitBuilder::make('HTTPS://WWW.Example.COM:443//a/./b/?utm_source=x&b=2&e=#frag');

$b->normalize()->toString();              // => 'https://www.example.com//a/b/?utm_source=x&b=2&e=#frag'
$b->canonicalize()->toString();           // => 'https://www.example.com/a/b/?b=2&e='
$b->lowercaseHost()->host();              // => 'www.example.com'
$b->normalizeScheme()->scheme();          // => 'https'
$b->removeDefaultPort()->port();          // => null
$b->removeDuplicateSlashes()->path();     // => '/a/./b/'
$b->removeDotSegments()->path();          // => '//a/b/'
$b->removeFragment()->fragment();         // => null
$b->removeEmptyParameters()->query();     // => 'utm_source=x&b=2'
$b->removeTrackingParameters()->query();  // => 'b=2&e='
$b->removeWWW()->host();                  // => 'Example.COM'
UrlKitBuilder::make('https://example.com/')->addWWW()->host();       // => 'www.example.com'
UrlKitBuilder::make('https://example.com/?')->removeEmptyQuery()->toString(); // => 'https://example.com/'
UrlKitBuilder::make('https://example.com/%7ea')->normalizeEncoding()->path(); // => '/~a'
```

## Validation and security

`isValid($schemes = null)`, `isAbsolute()`, `isRelative()`, `isSecure()`, `isHTTP()`, `isHTTPS()`,
`isExternal($base = root)`, `isInternal($base = root)`, `isSameOrigin()`, `isSameDomain()`,
`isSameHost()`, `hasFragment()`, `hasCredentials()`, `hasPort()`, `hasExtension()`, `isLocal()`,
`isSafe($policy = null)`, `checkSecurity($policy = null)`.

```php
$b = UrlKitBuilder::make('https://shop.example.com:8443/a.pdf#x');

$b->isValid();                                  // => true
$b->isAbsolute();                               // => true
UrlKitBuilder::make('/a')->isRelative();           // => true
$b->isSecure();                                 // => true
$b->isHTTP();                                   // => false
$b->isHTTPS();                                  // => true
$b->isExternal();                               // => true
$b->isInternal('https://shop.example.com');     // => true
$b->isSameOrigin('https://SHOP.example.com:8443/'); // => true
$b->isSameDomain('https://www.example.com');    // => true
$b->isSameHost('https://shop.example.com');     // => true
$b->hasFragment();                              // => true
$b->hasCredentials();                           // => false
$b->hasPort();                                  // => true
$b->hasExtension('pdf');                        // => true
UrlKitBuilder::make('http://localhost:3000')->isLocal(); // => true
$b->isSafe();                                   // => true
UrlKitBuilder::make('http://10.0.0.1/')->checkSecurity()->violations(); // => [Violation::PrivateNetwork]
```

## Conditional and functional helpers

| Method | Description |
|---|---|
| `when($condition, $callback, $default = null)` | Apply `$callback` when the condition (or the callable's result) is truthy; a `null` return keeps the builder |
| `unless($condition, $callback, $default = null)` | The opposite of `when()` |
| `tap($callback)` | Call `$callback` for side effects; returns the same builder |
| `pipe($callback)` | Return whatever `$callback` returns |
| `transform($callback)` | `$callback` must return a builder |
| `through(...$pipes)` | Apply several `transform()` steps in order |

```php
$b = UrlKitBuilder::make('https://example.com/');
$page = 3;

$b->when($page > 1, fn (UrlKitBuilder $u) => $u->setQuery('page', $page))->toString(); // => 'https://example.com/?page=3'
$b->unless(false, fn (UrlKitBuilder $u) => $u->setQuery('guest', 1))->toString();       // => 'https://example.com/?guest=1'
$b->tap(function (UrlKitBuilder $u): void {})->toString();                              // => 'https://example.com/'
$b->pipe(fn (UrlKitBuilder $u) => $u->host());                                          // => 'example.com'
$b->transform(fn (UrlKitBuilder $u) => $u->appendPath('docs'))->toString();             // => 'https://example.com/docs'
$b->through(
    fn (UrlKitBuilder $u) => $u->appendPath('docs'),
    fn (UrlKitBuilder $u) => $u->setQuery('lang', 'en'),
)->toString(); // => 'https://example.com/docs?lang=en'
```

## Comparison

`equals()`, `equivalent($other, $ignoreQueryOrder = false, $ignoreFragment = false)`, `contains()`,
`startsWith()`, `endsWith()`, `matches()`, `comparePath()`, `compareQuery()`, `compareOrigin()`,
`diff()`. See the static [comparison](static-api.md#i-comparison) section.

```php
$b = UrlKitBuilder::make('https://Example.com:443/docs/./intro?b=2&a=1#top');

$b->equals('https://example.com/docs/intro?b=2&a=1#top');     // => false
$b->equivalent('https://example.com/docs/intro?b=2&a=1#top'); // => true
$b->equivalent('https://example.com/docs/intro?a=1&b=2', ignoreQueryOrder: true, ignoreFragment: true); // => true
$b->contains('/docs/');                                         // => true
$b->startsWith('https://Example.com');                          // => true
$b->endsWith('#top');                                           // => true
$b->matches('https://Example.com:443/docs/**');                 // => true
$b->comparePath('/docs/intro');                                 // => true
$b->compareQuery('/?a=1&b=2', ignoreOrder: true);               // => true
$b->compareOrigin('https://example.com');                       // => true
$b->diff('https://Example.com:443/docs/./intro?b=2&a=1');       // => ['fragment' => ['from' => 'top', 'to' => null]]
```
