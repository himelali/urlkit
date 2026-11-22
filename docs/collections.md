# Collections

## Extracting URLs from text

```php
$text = 'Docs: https://example.com/docs. Blog (https://blog.example.org/post). Mail hello@example.com';

UrlKit::extractAll($text);    // => ['https://example.com/docs', 'https://blog.example.org/post']
UrlKit::extractFirst($text);  // => 'https://example.com/docs'
UrlKit::extractEmails($text); // => ['hello@example.com']
UrlKit::extractDomains($text); // => ['example.com', 'example.org']
```

A URL is `scheme://` followed by non-space characters:

- trailing punctuation (`.`, `,`, `;`, `!`, `?`, quotes) and unbalanced closing brackets are
  trimmed, while balanced ones are kept;
- candidates are then parsed strictly and skipped when invalid;
- bare `www.example.com` is not a URL;
- only `http` and `https` are extracted unless you pass schemes (`['*']` for all).

```php
UrlKit::extractAll('See https://en.wikipedia.org/wiki/Foo_(bar).'); // => ['https://en.wikipedia.org/wiki/Foo_(bar)']
UrlKit::extractAll('ftp://files.example.com/a and https://example.com', ['ftp']); // => ['ftp://files.example.com/a']
```

## Replacing and removing URLs

```php
$text = 'Read https://example.com/docs now.';

UrlKit::replaceURLs($text, fn (string $url): string => '<a href="' . htmlspecialchars($url) . '">link</a>'); // => 'Read <a href="https://example.com/docs">link</a> now.'
UrlKit::replaceURLs($text, '[link]'); // => 'Read [link] now.'
UrlKit::removeURLs($text);            // => 'Read  now.'
```

## UrlKitCollection

`UrlKit::extract()` and `UrlKit::collect()` return an immutable `UrlKitCollection` of `UrlKitBuilder` items.
Every operation returns a new collection. `UrlKitCollection::make()` throws for invalid items.

```php
$urls = UrlKit::collect(['https://b.com/x', 'https://a.com/y', 'https://B.com/x', '/relative']);

$urls->count();                    // => 4
$urls->toArray();                  // => ['https://b.com/x', 'https://a.com/y', 'https://B.com/x', '/relative']
$urls->unique()->toArray();        // => ['https://b.com/x', 'https://a.com/y', '/relative']
$urls->unique(normalized: false)->count(); // => 4
$urls->sort()->toArray();          // => ['/relative', 'https://B.com/x', 'https://a.com/y', 'https://b.com/x']
$urls->filter()->toArray();        // => ['https://b.com/x', 'https://a.com/y', 'https://B.com/x']
$urls->filter(fn (UrlKitBuilder $url): bool => $url->host() === 'a.com')->toArray(); // => ['https://a.com/y']
$urls->map(fn (UrlKitBuilder $url): UrlKitBuilder => $url->setQuery('ref', 1))->first()->toString(); // => 'https://b.com/x?ref=1'
$urls->normalizeAll()->last()->toString(); // => '/relative'
$urls->validateAll();              // => false
$urls->valid()->count();           // => 3
$urls->invalid()->toArray();       // => ['/relative']
$urls->domains();                  // => ['b.com', 'a.com', '']
array_keys($urls->groupByDomain()); // => ['b.com', 'a.com', '']
$urls->groupByDomain()['b.com']->toArray(); // => ['https://b.com/x', 'https://B.com/x']
$urls->merge(['https://c.com'])->count(); // => 5
$urls->isEmpty();                  // => false
$urls->all()[0]->host();           // => 'b.com'
json_encode(UrlKit::collect(['https://a.com'])); // => '["https:\/\/a.com"]'
count(iterator_to_array(UrlKit::collect(['https://a.com', 'https://b.com']))); // => 2
UrlKitCollection::make(['https://x.com'])->first()->host(); // => 'x.com'
UrlKitCollection::make()->last(); // => null
```

| Method | Description |
|---|---|
| `UrlKitCollection::make($urls)` | From strings, `URLComponents` or builders |
| `map($callback)` | Transform each URL (the callback receives the builder and the index) |
| `filter($callback = null)` | Keep matching URLs; without a callback, valid absolute URLs |
| `unique($normalized = true)` | Remove duplicates (compared after `normalize()` by default) |
| `sort($comparator = null)` | Stable sort, by URL string by default |
| `groupByDomain()` | `array<string, UrlKitCollection>` by registrable domain (`""` for no host) |
| `validateAll($schemes = null)` | Whether every URL is valid (true when empty) |
| `valid()`, `invalid()` | Split by validity |
| `normalizeAll()` | `normalize()` each URL |
| `domains()` | Unique registrable domains in order |
| `merge($urls)` | Append URLs or another collection |
| `first()`, `last()`, `all()`, `isEmpty()`, `count()` | Access |
| `toArray()`, `jsonSerialize()`, `getIterator()` | Export and iteration |

## Bulk helpers on the static API

```php
UrlKit::validateAll(['https://example.com', 'nope']);              // => [true, false]
UrlKit::normalizeAll(['a' => 'HTTPS://Example.com', 'b' => 'http://X.com:80/a']); // => ['a' => 'https://example.com/', 'b' => 'http://x.com/a']
UrlKit::normalizeAll(['https://exa mple.com']);                    // throws InvalidURLException
```
