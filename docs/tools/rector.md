# Rector

**Identifier**: `phpqaci.rector`

Automated refactoring over the checked paths: Safe-function conversion, PHPUnit upgrades and the
PHP 8.5 level set. Rector mutates code, so it runs first, in the coding-standards phase, before
anything validates.

## What it is about

Rector applies deterministic, config-driven rewrites: `\Safe\*` replacements for functions that
return `false` on failure, PHPUnit API upgrades, and the PHP 8.5 migration rules. Because every
edit is reproducible from the config, the lane treats its own output as authoritative: a writable
run prints an advisory telling the developer to keep and commit what Rector produced rather than
revert it.

## How it runs

Up to four passes, each a separate Rector process over the committed
`vendor-phar/rector.phar`, in this order. The first pass that fails ends the lane.

| Pass               | Config                                             | Paths                                                                                            |
| ------------------ | -------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| `Safe`             | `rector-safe.php` (project override or shipped)    | the checked paths                                                                                |
| `PHPUnit`          | `rector-phpunit.php` (project override or shipped) | the tests directory, or with `-p` only the checked paths inside it (skipped when there are none) |
| `Project Specific` | `rector.php` and/or `qaConfig/rector.php`          | the checked paths, one pass per file                                                             |
| `PHP 8.5`          | `rector-php85.php` (project override or shipped)   | the checked paths                                                                                |

The `Project Specific` and `PHP 8.5` passes are alternatives: when a project ships its own
`rector.php` in either location the shipped PHP 8.5 config is skipped, on the assumption that the
project config covers it. Its `skip()` list is then the project's own: a project config that
includes the `CODING_STYLE` set should skip `SplitGroupedClassConstantsRector`, as the shipped
one does, or a split grouped constant loses its declared type
([rectorphp/rector#9928](https://github.com/rectorphp/rector/issues/9928)).

Each process runs from the project root with `--autoload-file vendor/autoload.php`,
`--clear-cache`, and two values exported in the environment, which the shipped configs read
the way they read any setting: the ignored paths newline-joined in `rectorIgnorePaths`, which
go into `skip()`, and the project's Rector cache directory, `var/qa/cache/rector`, in
`rectorCacheDir`. Each shipped config leaves the cache storage to Rector (its file cache) and sets its
`cacheDirectory` at `<rectorCacheDir>/files` and its `containerCacheDirectory` at
`<rectorCacheDir>/container` (creating both, because Rector needs the container directory to
exist). Rector's own default is the system temp directory, which every project and every
concurrent run on a host shares: two projects running QA at the same time would clear each
other's `/tmp/rector_cached_files`. Run standalone, with no `rectorCacheDir`, a shipped config
uses `var/qa/cache/rector` under the working directory. `TMPDIR` is set to
`var/qa/cache/rector/tmp`, a sibling of the cache directories because `--clear-cache`
deletes the one it clears, so nothing else Rector or PHP writes to the temp directory is shared
either. `ShippedRectorConfigsBootAgainstTheBundledPharTest` runs every shipped config against
`vendor-phar/rector.phar` and fails if one cannot boot or writes to the system temp directory.

- In the full pipeline, first in the coding-standards phase.
- Standalone: `vendor/bin/qa -t rector` (alias `-t r`); supports `-p <path>`.
- **Read-only run** (`QA_READONLY=1`, GitHub Actions): every pass gets `--dry-run`. Exit 0 passes;
  exit 2 (pending changes) fails with the read-only remediation block; any other exit is a genuine
  Rector error and crashes the lane, which is never retried.
- **Writable run**: changes are applied. Any non-zero exit fails the lane, and an interactive run
  offers a retry. After every pass succeeds the writable advisory is printed.
- A missing `vendor-phar/rector.phar` crashes the lane before any pass runs.
- The `Safe` pass needs `thecodingmachine/safe` (or `shish/safe`) in `composer.json`'s
  `require`, not `require-dev`: the code it writes calls `\Safe\*` functions at run time. The
  shipped `rector-safe.php` checks this before converting anything and otherwise stops the pass
  with the `composer require` that fixes it.

### A writable run repeats until nothing changes

Each tool in the coding-standards phase reads what the tools before it wrote, never what the tools
after it write. PHP CS Fixer runs after Rector and can create work for it: `final_class` makes a
class final, and only then do Rector's final-class rules (`PrivatizeFinalClassConstantRector`,
`RemoveFinalFromConstRector`, ...) apply. One pass would leave that work for the read-only run,
which would then fail on a tree a writable run had just fixed.

So in a writable run, the full pipeline and `-t allCS` repeat the whole phase until a pass leaves
every file under the checked paths as it found it, at most three passes
([`RepeatUntilSettled`](../../src/Pipeline/Runner/RepeatUntilSettled.php)). Each repeat is
announced with the number of files the previous pass changed. A phase still changing files on
the third pass has tools that undo each other, or a chain of changes longer than three passes:
the run prints a warning naming those files and carries on, and the read-only run reports what
is left. A pass in which a tool fails is not
repeated. A read-only run, and a single tool such as `-t rector`, run once.

## How to fix a failure

- **Pending changes in a read-only run**: apply them where writes are allowed and commit:
  ```
  QA_READONLY=0 vendor/bin/qa -t rector
  git add -A && git commit
  ```
- **A genuine Rector error**: the output above the identifier names the cause (an invalid config,
  a parse failure, a missing autoload file). Fix that; retrying cannot help.
- **`cannot load <config>: it refers to a class the bundled Rector does not have`**: a project
  Rector config uses a class this Rector release lacks. The lane names the file and line and
  crashes, in a writable run too, because a retry cannot help. The commonest cause is
  `cacheClass(MemoryCacheStorage::class)`, below.
- **A downstream error after a writable run**: keep the Rector edit and fix the cause it surfaced
  (narrow a type, add a missing test). Never revert Rector output to make another gate pass.

## A config that names an empty set

Rector keeps some retired set names and points them at nothing: `LevelSetList::UP_TO_PHP_*` and
the per-version PHP sets. The run exits 0 having upgraded nothing, so the lane fails on Rector's
warning. Delete the set and call `withPhpSets()` instead.

## Rector never writes code PHPStan rejects

PHPStan wins. A rewrite Rector makes that PHPStan then reports can never be made green, because
Rector redoes it on every writable run, so the shipped `rector-php85.php` skips the rules that
make them. Only those rules are skipped; the rest of their sets still run.

- `TernaryToNullsafeCoalesceRector` rewrites `null !== $x->name ? $x->name->name : 'anonymous'`
  into `$x->name?->name ?? 'anonymous'`, and PHPStan reports `nullsafe.neverNull` for the `?->`
  on the left of `??`. The ternary stays as written (or write `$x->name->name ?? 'anonymous'`,
  which both tools accept).
- `StringClassNameToClassConstantRector` rewrites a class name inside a string into `::class`,
  including classes only Rector can load, and PHPStan reports `class.notFound`. Strings stay as
  written.

`ShippedRectorOutputPassesPhpstanTest` is the guard: it runs the shipped configs over
`tests/assets/RectorVersusPhpstan/`, one fixture per known clash with a comment naming the pair of
rules, then runs PHPStan over the result and names each fixture that fails. A project config that
includes these sets, or calls `withPhpSets()`, should skip the same rules.

The shipped `rector-phpunit.php` follows the same rule. With PHPUnit 12.5.2 or newer locked,
`PHPUnitSetList::COMPOSER_BASED` holds `AllowMockObjectsWhereParentClassRector` (any subclass of
Symfony's `TypeTestCase`) and `AllowMockObjectsForDataProviderRector` (a `#[DataProvider]` test
whose mock has a `->method()` with no `expects()`). Both add `#[AllowMockObjectsWithoutExpectations]`,
which [`phpqaci.forbiddenAttribute`](../phpstan-rules/forbid-allow-mock-without-expectations.md)
bans, so both are skipped. For a dependency without expectations, use `createStub()`; no attribute
is needed. `ShippedPhpunitRectorAddsNoBannedAttributeTest` is the guard: it runs the shipped
config over `tests/assets/rectorAllowMockAttribute/`, then runs the rule over the result. A project
`rector-phpunit.php` override should skip the same two rules.

## Rector never marks an asserting test as not asserting

`AddDoesNotPerformAssertionToNonAssertingTestRector`, which `PHPUnitSetList::COMPOSER_BASED` holds
for PHPUnit 6.0 and newer, adds `#[DoesNotPerformAssertions]` to a test that neither asserts nor
calls a method that does. It follows `$this->m()`, `self::m()` and `parent::m()` into the method
called, so a test that overrides an asserting parent test to attach a `#[DataProvider]`, and whose
body is only `parent::<the same method>()`, is left as it is. The attribute on such a test would
make PHPUnit report it risky ("This test is not expected to perform assertions but performed N
assertions"), which fails a run under `failOnRisky`. A test that genuinely asserts nothing is given
the attribute on a writable run, and a read-only run fails on it until the change is applied.

The bundled Rector before 2.8.5 did not follow `parent::` calls, and `rector-phpunit.php` skipped
the rule for it. A project `rector-phpunit.php` override that still skips the rule loses the
attribute on tests that assert nothing, and may drop the skip.

`ShippedPhpunitRectorKeepsParentDelegatingTestsAssertingTest` is the guard: it runs the shipped
config over `tests/assets/rectorDoesNotPerformAssertions/`, checks the delegating tests are left
unmarked, and runs PHPUnit with `--fail-on-risky` over the result. It also runs a control that
asserts nothing through the rule alone and through the shipped config, and fails unless both mark
it, so a rule that no longer runs cannot pass the check on the delegating tests.

## A project config that sets its own cache

Rector 2.7 removed `Rector\Caching\ValueObject\Storage\MemoryCacheStorage`. A project
`rector.php` or `qaConfig/rector.php`, or a `qaConfig/rector-safe.php`, `rector-phpunit.php`
or `rector-php85.php` override, copied from an older shipped config that called
`cacheClass(MemoryCacheStorage::class)` now fails before Rector processes a file, with Rector's
own message:

```text
[ERROR] Expected an instance of this class or to this class among its parents
        "Rector\Caching\Contract\ValueObject\Storage\CacheStorageInterface".
        Got: "Rector\Caching\ValueObject\Storage\MemoryCacheStorage"
```

Rector 2.8 removed `RectorConfig::cacheClass()` altogether, so a config that still calls it,
with any class, fails with:

```text
[ERROR] Call to undefined method Rector\Config\RectorConfig::cacheClass()
```

The lane recognises that message for that one method, the message above, and Rector's "Expected an existing class name" for any other
class the config names that does not exist, finds the line in the config that pass ran (a
comment is skipped), and stops with the message below. It reads only an `[ERROR]` block that
starts with the marker, from a pass that exited 1; a pass with pending changes (exit 2) is not
looked at, and nothing between Rector's `begin diff` and `end diff` lines is, so a source line
that quotes the message opens no block.

```text
Rector ('Project Specific') cannot load qaConfig/rector.php: it refers to a class the bundled Rector does not have.
  qaConfig/rector.php:9: $rectorConfig->cacheClass(MemoryCacheStorage::class);
Rector does not accept "Rector\Caching\ValueObject\Storage\MemoryCacheStorage" as a cache storage.
Remove the cacheClass(...) call. Rector then uses its own file cache, which php-qa-ci keeps under var/qa/cache/rector.
```

To migrate, delete the `cacheClass(...)` call, and its `use` line if nothing else needs it. Do
not replace it with another storage: there is no replacement call. A pass runs with only the config it is given, so the
shipped cache setting is not inherited: a project config that says nothing about caching gets
Rector's default `FileCacheStorage`, which the lane keeps in the project too, because it points
`TMPDIR` at `var/qa/cache/rector/tmp`. The shipped configs set the cache directories themselves, with `files`
and `container` directories under `var/qa/cache/rector` (the `rectorCacheDir` the lane
exports), so a copy of a current shipped config carries that setting. A project override copied
before this release can be recopied from `vendor/lts/php-qa-ci/configDefaults/generic/`
instead of edited.

A project config that keeps a `cacheDirectory(...)` or `containerCacheDirectory(...)` call of its
own is not stopped, but its cache is then outside `var/qa/cache/rector`, shared with whatever
else uses that path. The directory given to `containerCacheDirectory()` has to exist before
Rector reads the config.

## Implementation

- Lane: [`RectorTool`](../../src/Pipeline/Lane/RectorTool.php).
- Stale project config detection: [`StaleConfigDiagnosis`](../../src/Pipeline/Lane/Rector/StaleConfigDiagnosis.php).
- Read-only remediation text: [`ReadOnlyGuidance`](../../src/Pipeline/Lane/ReadOnlyGuidance.php),
  shared with [PHP CS Fixer](phpCsFixer.md).
- Shipped configs: [`rector-safe.php`](../../configDefaults/generic/rector-safe.php),
  [`rector-phpunit.php`](../../configDefaults/generic/rector-phpunit.php),
  [`rector-php85.php`](../../configDefaults/generic/rector-php85.php).
