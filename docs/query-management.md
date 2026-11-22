# Query management

## Semantics

A query is an **ordered list of key/value pairs**, as in the WHATWG `URLSearchParams` standard,
with PHP-style nested arrays on top.

- **Repeated keys are kept.** `getQueries()` uses "last value wins", like `$_GET`.
- **`addQuery()` appends** (`URLSearchParams::append`). **`setQuery()` replaces** every occurrence
  at the position of the first one (`URLSearchParams::set`).
- **A name matches its bracket forms.** `hasQueryKey($url, 'filter')` is true for `filter[a]=1`,
  and `removeQuery($url, 'filter')` removes every `filter[...]` pair.
- **Decoding works like `$_GET`** (`+` and `%20` are spaces), but keys are never mangled:
  `parse_str()` turns `user.name` into `user_name`, URLKit does not.
- **Values:** `null` gives a bare key (`flag`), booleans give `1`/`0`, lists give `key[0]`,
  `key[1]`, and an empty array produces nothing.
- **Untouched pairs keep their original encoding.** New pairs are RFC 3986 encoded.
- **When the last parameter is removed, the `?` is removed too.** An operation that changes
  nothing leaves the URL byte-for-byte unchanged.

## Reading

```php
$url = 'https://example.com/s?q=php+url&tags[]=a&tags[]=b&filter[color]=red&flag&user.name=x';

UrlKit::getQuery($url, 'q');             // => 'php url'
UrlKit::getQuery($url, 'filter[color]'); // => 'red'
UrlKit::getQuery($url, 'missing', 'd');  // => 'd'
UrlKit::getQuery($url, 'flag');          // => ''
UrlKit::getQueries($url);                // => ['q' => 'php url', 'tags' => ['a', 'b'], 'filter' => ['color' => 'red'], 'flag' => '', 'user.name' => 'x']
UrlKit::hasQueryKey($url, 'filter');     // => true
UrlKit::queryCount($url);                // => 5
UrlKit::queryKeys($url);                 // => ['q', 'tags', 'filter', 'flag', 'user.name']
UrlKit::queryValues('https://example.com/?a=1&b=2'); // => ['1', '2']
UrlKit::queryString($url);               // => 'q=php+url&tags[]=a&tags[]=b&filter[color]=red&flag&user.name=x'
UrlKit::queryString('https://example.com/'); // => ''
```

For repeated plain keys, every value is available from the value object:

```php
UrlKit::parse('https://example.com/?a=1&a=2')->toQuery()->all('a'); // => ['1', '2']
UrlKit::getQuery('https://example.com/?a=1&a=2', 'a');             // => '2'
```

## Changing

```php
$url = 'https://example.com/p?page=1&sort=asc';

UrlKit::addQuery($url, 'page', 2);                   // => 'https://example.com/p?page=1&sort=asc&page=2'
UrlKit::setQuery($url, 'page', 2);                   // => 'https://example.com/p?page=2&sort=asc'
UrlKit::setQuery($url, ['page' => 3, 'q' => 'a&b']); // => 'https://example.com/p?page=3&sort=asc&q=a%26b'
UrlKit::updateQuery($url, ['page' => 9, 'new' => 1]); // => 'https://example.com/p?page=9&sort=asc'
UrlKit::replaceQuery($url, ['only' => 'this']);      // => 'https://example.com/p?only=this'
UrlKit::removeQuery($url, 'sort');                   // => 'https://example.com/p?page=1'
UrlKit::removeQuery($url, ['page', 'sort']);         // => 'https://example.com/p'
UrlKit::clearQuery($url);                            // => 'https://example.com/p'
UrlKit::toggleQuery($url, 'sort');                   // => 'https://example.com/p?page=1'
UrlKit::toggleQuery($url, 'debug', 1);               // => 'https://example.com/p?page=1&sort=asc&debug=1'
UrlKit::renameQuery($url, 'sort', 'order');          // => 'https://example.com/p?page=1&order=asc'
```

Value types:

```php
UrlKit::addQuery('https://example.com/', [
    'active' => true,
    'deleted' => false,
    'flag' => null,
    'ids' => [1, 2],
    'none' => [],
]); // => 'https://example.com/?active=1&deleted=0&flag&ids%5B0%5D=1&ids%5B1%5D=2'
```

## Merging nested parameters

`mergeQuery()` merges arrays recursively (`array_replace_recursive()`); scalars replace:

```php
$url = 'https://example.com/?filter[color]=red&filter[size]=s&page=1';

UrlKit::getQueries(UrlKit::mergeQuery($url, ['filter' => ['size' => 'm', 'brand' => 'x'], 'page' => 2])); // => ['filter' => ['color' => 'red', 'size' => 'm', 'brand' => 'x'], 'page' => '2']
```

## Filtering and sorting

```php
$url = 'https://example.com/?b=2&a=1&c=&utm_source=x';

UrlKit::onlyQuery($url, ['a', 'b']);   // => 'https://example.com/?b=2&a=1'
UrlKit::exceptQuery($url, ['c']);      // => 'https://example.com/?b=2&a=1&utm_source=x'
UrlKit::filterQuery($url, fn (mixed $value): bool => $value !== ''); // => 'https://example.com/?b=2&a=1&utm_source=x'
UrlKit::sortQuery($url);               // => 'https://example.com/?a=1&b=2&c=&utm_source=x'
UrlKit::sortQuery($url, fn (string $x, string $y): int => strcmp($y, $x)); // => 'https://example.com/?utm_source=x&c=&b=2&a=1'
```

The sort is stable: repeated keys keep their relative order. Queries are never sorted unless you
ask for it.

## Encoding is preserved

```php
UrlKit::setQuery('https://example.com/?q=caf%c3%a9&tags[]=a,b&x=1', 'x', 2); // => 'https://example.com/?q=caf%c3%a9&tags[]=a,b&x=2'
UrlKit::getQueries('https://example.com/??a=1');                            // => ['?a' => '1']
```

In `https://example.com/??a=1` the query component is `?a=1`, so the first key is `?a`.

## The URLQuery value object

`UrlKit::parse($url)->toQuery()` returns an immutable `URLQuery` with the same operations
(`get()`, `all()`, `add()`, `set()`, `merge()`, `remove()`, `only()`, `except()`, `filter()`,
`sort()`, `rename()`, `toggle()`, `pairs()`, `toArray()`, `toString()`):

```php
$query = URLQuery::fromArray(['page' => 2])->add('tag', 'a')->add('tag', 'b');

$query->toString(); // => 'page=2&tag=a&tag=b'
$query->pairs();    // => [['page', '2'], ['tag', 'a'], ['tag', 'b']]
```
