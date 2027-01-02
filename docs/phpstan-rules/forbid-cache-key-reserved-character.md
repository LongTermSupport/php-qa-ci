# `phpqaci.cacheKeyReservedCharacter` — no reserved character in a cache key

**Rules**: `ForbidCacheKeyReservedCharacterRule`, `ForbidCacheKeyReservedCharacterVariableRule`
**Bundle**: [`rules-default.neon`](../../rules-default.neon) (always on)

## What fires

A character PSR-6 reserves, `{}()/\@:`, written into the key of one of these calls:

| Receiver type                            | Methods                                                        |
| ---------------------------------------- | -------------------------------------------------------------- |
| `Psr\Cache\CacheItemPoolInterface`       | `getItem`, `hasItem`, `deleteItem`, `getItems`, `deleteItems`  |
| `Psr\SimpleCache\CacheInterface`         | `get`, `set`, `has`, `delete`, `getMultiple`, `deleteMultiple` |
| `Symfony\Contracts\Cache\CacheInterface` | `get`, `delete`                                                |

Only text the code itself writes is judged: a literal or a constant (`Foo::class` holds a `\`,
`__METHOD__` holds `:`), each side of a concatenation, the text between the variables of an
interpolated string, a `sprintf()` format and its arguments, and the branches of `?:`, `??` and a
ternary. A parameter, a property, or what another function or method returns is judged only when
PHPStan knows its literal value, from its declared or PHPDoc type. A list of keys is read when it
is written as an array literal.

A key put together in a variable first is reported at the call. The last write above the call
decides, and a `.=` adding a reserved character counts. A `foreach`, a destructuring, a reference
and a by-reference argument or closure use each replace the value with one that is not judged, and
so does passing it to a callee whose signature cannot be read, such as `$callback($key)`. A
write in a branch, loop or `try` that the call is outside of is not judged, and nor is one outside
the closure or arrow function that makes the call. That is read by line, not by control flow.

An `Illuminate\Contracts\Cache\Repository` receiver is not judged: Laravel's cache accepts these
characters.

```php
$pool->getItem('user:' . $id);
$key = $prefix . ':' . $name;
$cache->get($key, $callback);
```

## Why this is a hazard

PSR-6 reserves these characters, and some implementations never enforced it. One that does, such as
a newer release of `symfony/cache`, throws `InvalidArgumentException` on every such lookup. Where the
caller catches broadly and falls back to an empty value, a routine security update renders pages
with data missing and nothing fails loudly.

## The correct construction

Join the parts with a character that is not reserved, and encode any part whose value is not under
the code's control:

```php
$pool->getItem('user.' . $id);
$key = $prefix . '.' . rawurlencode($name);
```

`rawurlencode()` leaves only letters, digits, `-_.~` and `%`, so no reserved character survives and
distinct inputs stay distinct.

A value the rule cannot see can still hold a reserved character. A test of the project's key builder
covers that: give it each of the reserved characters and assert the cache library accepts the key.

## If you believe an instance is legitimate

Put it in `ignoreErrors` in the project's `phpstan.neon` with a path and this identifier, where it
is visible and can be reviewed.
