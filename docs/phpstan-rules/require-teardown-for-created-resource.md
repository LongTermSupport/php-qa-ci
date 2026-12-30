# `phpqaci.resourceWithoutTeardown` and `phpqaci.rawResourceCreation` — what a test creates, it releases on every exit

**Rules**: `RequireTeardownForCreatedResourceRule` (`phpqaci.resourceWithoutTeardown`),
`RequireTeardownForRawResourceCreationRule` (`phpqaci.rawResourceCreation`)
**Bundle**: [`rules-optional.neon`](../../rules-optional.neon) (opt in)

## What fires

In test code only (a file under the project's own `tests/`, or a class with a namespace
segment ending in `Tests`):

- **`phpqaci.resourceWithoutTeardown`**: a call to a creator, a method carrying
  `#[RequiresTeardown('<teardown>')]` (a static call whose class is known, or `new X(...)` when
  `X`'s constructor carries it), that is not released on every exit.
- **`phpqaci.rawResourceCreation`**: a string holding `CREATE DATABASE` or `CREATE SCHEMA`, in any
  case, that is not released on every exit and is not an argument to an attributed creator.

```php
final class ScratchDatabase
{
    #[RequiresTeardown('drop')]
    public static function create(): self { ... }

    public function drop(): void { ... }
}

public function testImport(): void
{
    $database = ScratchDatabase::create();   // flagged: nothing drops it if the test fails
    $this->importer->import($database);
    $database->drop();                       // runs only when nothing above threw
}

public function testSchema(PDO $connection): void
{
    $connection->exec('CREATE DATABASE scratch_import');   // flagged: phpqaci.rawResourceCreation
}
```

Each creation is judged on its own, by its source line. It is released when one of these holds:

1. A `finally` in the same method that **ends at or after** the creation calls the teardown
   method, itself or through a method of the class it calls through `$this->`, `self::` or
   `static::`.
2. The same method calls a registrar (default `register_shutdown_function`) **on or after** the
   creation's line.
3. The creation is in a setup hook (default `setUp`, `setUpBeforeClass`) and a teardown hook of the
   class (default `tearDown`, `tearDownAfterClass`) calls the teardown method.

A `finally` or a registrar before the creation covers nothing: it cannot hold what does not yet
exist. A class `tearDown()` covers only what `setUp()` created, never a resource a test method
creates for itself. For raw SQL, the release is a call to a configured teardown method name
(default `dropDatabase`, `dropSchema`) or a string holding `DROP DATABASE` / `DROP SCHEMA`.

## Why this is a hazard

A test that fails, throws or is killed stops at that line. Anything it created and meant to
release further down stays: a scratch database on the shared server, a directory under the temp
root, a child process still listening on its port, a kernel's cache on disk. Nobody notices one.
Over hundreds of red runs the server fills with leftovers, a later run collides with a name a dead
one left, and a disk fills on a machine nobody is looking at.

The release on the last line of the test is exactly the one that does not run when it matters,
because the runs that need the cleanup most are the ones that failed. Only a release that runs on
every exit, whatever the outcome, keeps the environment clean.

## The correct construction

**Mark the creator** with the package's attribute, or a project-defined one whose first argument
is the teardown method:

```php
use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;

final class TempDirectory
{
    #[RequiresTeardown('remove')]
    public static function make(): string { ... }

    public static function remove(string $path): void { ... }
}
```

The teardown is called on the object the creator returns, or on the creator's own class for a
static teardown. A test helper that wraps a creator carries the attribute too: what it creates is
its caller's to release, so the helper itself is not judged.

**Release it in a `finally`** that ends after the creation:

```php
$database = ScratchDatabase::create();
try {
    $this->importer->import($database);
} finally {
    $database->drop();
}
```

**Or pair `setUp()` with `tearDown()`**, which PHPUnit runs after a failing test too:

```php
protected function setUp(): void
{
    $this->database = ScratchDatabase::create();
}

protected function tearDown(): void
{
    $this->database->drop();
}
```

**Or register a shutdown function right after the creation**, which also runs when the run is cut
short by a fatal error or `exit`:

```php
$database = ScratchDatabase::create();
register_shutdown_function(static function () use ($database): void {
    $database->drop();
});
```

For raw creation SQL, move it into a creator marked `#[RequiresTeardown]`, so the creation and its
release are named in one place, or drop it in a `finally` the same way.

## Configuration

Every list is a parameter of `phpqaciRequiresTeardown` in `rules-optional.neon`, overridable in a
project's `phpstan.neon`: `attributeClasses` (the attributes that mark a creator; a project that
marks production code lists its own so that code need not use this dev-only package),
`setupHooks`, `teardownHooks`, `registrars` (function names, or `Class::method` for a static
method), `testNamespaceMarkers` and `rawTeardownMethods`.

## Known limits

The rule reads one method and its class. It does not see:

- **A teardown in another method's `finally`**: a helper that creates and returns while its caller
  releases is judged at the helper, unless the helper carries the attribute.
- **A creation in a closure, arrow function or anonymous class**: that code runs at another time,
  if at all, so it is not judged.
- **An inherited `tearDown()`**: a teardown hook declared in a parent class or a trait is not read,
  so a creation in `setUp()` released only there is reported.
- **A different object than the one created**: the teardown is matched by method name, so a
  `finally` that calls `drop()` on some other object counts as a release.
- **A killed run**: `SIGKILL`, an out-of-memory kill or a pulled plug skips every `finally`,
  `tearDown()` and shutdown function alike. No static rule can see that. A project that creates
  shared resources also needs a run-level safety net, such as a shutdown function registered at
  creation together with a sweep at the start of the next run that removes leftovers by a name
  prefix only tests use.

## If you believe an instance is legitimate

Ask what releases the resource when the test fails on the line after the creation. If the answer
is "a later test" or "the next deploy", that is the leftover the rule exists to prevent.

Inline `@phpstan-ignore` is itself banned by `phpqaci.inlinePhpstanIgnore`; an irreducible case
belongs in `ignoreErrors` in the project's `phpstan.neon`, with a path and the identifier, where it
is visible and reviewable.
