# `phpqaci.unparsableReadAsEmpty` — an unreadable document is not an empty one

**Rule**: `ForbidUnparsableReadAsEmptyRule`
**Bundle**: [`rules-default.neon`](../../rules-default.neon) (always on)

## What fires

A `json_validate()` failure answered with an empty array and nothing else:

```php
if (!json_validate($contents)) {
    return [];
}
```

Also the guard as one side of `||`, and a ternary on `json_validate()` whose failing branch is
`[]`.

## Why

The caller cannot tell the answer from that of a document which declares nothing. A typing
mistake in a file somebody wrote then reads as though they had written nothing, and no message
says why their settings have no effect.

## How to fix it

Say what is wrong where the person will see it, throw, or return `null` and have the caller say
it:

```php
if (!json_validate($contents)) {
    throw new InvalidArgumentException($path . ' is not valid JSON: ' . json_last_error_msg());
}
```

Where the lookup has to carry on, give the caller the problem as a value it prints.

## What it does not report

A `null` or `false` answer, which differs from every empty document, and a guard that does
something before returning.
