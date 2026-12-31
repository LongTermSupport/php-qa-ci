# PHPQA PHPUnit

Full documentation about how you can use and configure PHPUnit in your PHPQA project.

PHPUnit is installed as a Composer dependency (not a PHAR).

## Iterative Mode

When you have tests that are failing and you are working towards getting everything green, try iterative mode:

```bash
vendor/bin/qa -t uniterate
```

This will run PHPUnit in isolation. The first run will be a full run (unless you have done one previously). Subsequent runs will run your failed tests first and will stop on the first error.

This allows you to quickly iterate on your test suite and push it towards getting everything passing.

## A bare `phpunit` run

PHPUnit run by itself looks for `phpunit.xml`, `phpunit.dist.xml` or `phpunit.xml.dist` in the
current directory only, so a configuration under `qaConfig/` is not read and the result cache
lands beside the binary. When the project root has none, the lane prints a notice, not a failure,
with the command to add one, normally `ln -s qaConfig/phpunit.xml phpunit.xml`. PHPUnit resolves
the link and reads the file's relative paths from its real place.

## Quick Tests

There is an environment variable for PHPUnit called `phpUnitQuickTests`.

Using this, you can allow your tests to take a different path, skip tests etc if they are long running.

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MyTest extends TestCase
{
    /** The pipeline exports phpUnitQuickTests=1 into the test process on a quick run. */
    private const string QUICK_TESTS = 'phpUnitQuickTests';

    protected function setUp(): void
    {
        if (isset($_SERVER[self::QUICK_TESTS]) && 1 === (int) $_SERVER[self::QUICK_TESTS]) {
            return;
        }
        // unnecessary setup stuff if not doing long running tests
    }

    public function testLongRunningThing(): void
    {
        if (isset($_SERVER[self::QUICK_TESTS]) && 1 === (int) $_SERVER[self::QUICK_TESTS]) {
            self::markTestSkipped('Quick tests is enabled');
        }
        // long running stuff
    }
}
```

This allows you to easily skip certain tests as part of the QA pipeline, enabling faster iteration.

Generally in CI you would always run your full suite of tests, but in local development you might decide to enable quick tests mode.

### Running With Full Tests

If you are using the quick tests approach but would like to run the full pipeline with full tests:

```bash
phpUnitQuickTests=0 vendor/bin/qa
```

## Coverage

If enabled, the PHPUnit command will generate both textual output and HTML coverage.

The coverage report will go into the project root `/var` directory as configured in [configDefaults/generic/phpunit.xml](./../../configDefaults/generic/phpunit.xml).

If you want to override the coverage report location, you will need to override this config file as normal.

You can enable the coverage report on the fly:

```bash
phpUnitCoverage=1 vendor/bin/qa
```

You might decide to do this if you are running these tests in CI, as you can see in [ci.bash](./../../ci.bash).

### Config Changes When Generating Coverage

Generating coverage can cause a dramatic speed degradation. The exact run configuration depends on
whether you are in CI:

- The suite always runs to completion — it does **not** stop on the first failure. (Stop-on-failure
  flags apply only in the separate iterative mode, `vendor/bin/qa -t uniterate`; they were
  deliberately removed from the CI coverage path so CI reports every failure.)
- Test time limits (`@small` / `@medium` / `@large`) are **only** skipped when generating coverage
  **in CI** (`CI=true`). A local coverage run (`phpUnitCoverage=1 vendor/bin/qa` with `CI` unset)
  still enforces the time limits, so long tests can hit them.

### Guarding on the Coverage Driver

A project that wants its coverage-enabled PHPUnit configuration to fail fast when it is run without
coverage can check for a driver in a test bootstrap. When pcov is the
[coverage driver](../configuration.md#coverage-driver) the lane runs PHPUnit with
`XDEBUG_MODE=off`, so a guard must accept pcov before it looks at Xdebug. The lane starts PHPUnit with the `XDEBUG_MODE`
environment variable set (see [How the lane runs](#how-the-lane-runs)), and Xdebug lets that
variable win over the ini file. `ini_get('xdebug.mode')` returns the ini value only, so on a host
whose ini says another mode (`debug` for IDE debugging, say) a guard that reads it rejects a run
the pipeline started correctly, and the suite stops in the bootstrap before a test runs.

Accept an enabled pcov, then read the Xdebug environment variable first and the ini value second.
This calls no pcov or `xdebug_*` function, so it needs no extension declared:

```php
$pcov = extension_loaded('pcov') && '1' === ini_get('pcov.enabled');

$mode = getenv('XDEBUG_MODE');
if (false === $mode || '' === $mode) {
    $mode = (string) ini_get('xdebug.mode');
}

if (!$pcov && !str_contains($mode, 'coverage')) {
    throw new RuntimeException('Run with pcov enabled or XDEBUG_MODE=coverage, as `vendor/bin/qa` does.');
}
```

An empty variable falls back to the ini value, as Xdebug itself does, and an unset one makes
`getenv()` return `false`.

`xdebug_info('mode')` reports the mode in force, with the variable applied, and is the other
correct check. It uses an extension the project has not declared, so on a host where Xdebug is
loaded the [dependency analyser](composerDependencyAnalyser.md) reports `ext-xdebug` as a
shadow dependency, and rightly: declare it in `require-dev`. The consequence is that every `composer install` then
checks for the extension, including a CI job whose PHP is set up without coverage (the shipped
`qa-autofix.yml` template sets up PHP with `coverage: none`), unless that install ignores the
requirement (`--ignore-platform-req=ext-xdebug`). The environment-first guard above avoids the
choice.

### Speed Impact of Enabling Coverage

If coverage is enabled, the tests run with a coverage driver collecting. With Xdebug this on its own has a dramatic impact on the speed of PHP execution; pcov, which the pipeline prefers when it is loaded, costs far less (see [Coverage driver](../configuration.md#coverage-driver)).

This is in addition to the time required to actually generate and write the coverage reports. For a large test suite the time impact can be significant.

### Persistently Setting Coverage or Quick Tests

If in your development session you want to configure PHPUnit to run as quickly as possible, you can disable coverage persistently:

#### For Fastest Iterations

```bash
export phpUnitQuickTests=1
```

Then every time you run `vendor/bin/qa` it will be as if you ran it like `phpUnitQuickTests=1 vendor/bin/qa`.

#### For Most Comprehensive Checking

For the most comprehensive checking, you need coverage enabled and quick tests disabled:

```bash
export phpUnitQuickTests=0
export phpUnitCoverage=1
```

## Paratest

You can run multiple sets of PHPUnit tests in parallel using [paratest](https://github.com/paratestphp/paratest).

Currently this is experimental and will not work in all situations.

To enable paratest, simply install it. If it is found, the QA process will use it:

```bash
composer require --dev brianium/paratest
```

The lane passes ParaTest the same flags it passes PHPUnit (the strictness flags such as `--fail-on-risky` and `--strict-global-state`, the display flags and the mode flags), and checks every one of them against the options the installed ParaTest lists in its own `--help` before running. It does not use a version number or a single option to decide.

| ParaTest      | Lists those flags | Result                                                                                                   |
| ------------- | ----------------- | -------------------------------------------------------------------------------------------------------- |
| 7 and later   | yes               | supported: the same flags as PHPUnit, no `--phpunit` option (ParaTest runs the project's PHPUnit itself) |
| 6 and earlier | no                | refused: the lane fails naming the ParaTest version and each flag it lacks, and does not run it          |

ParaTest 5 still has a `--phpunit` option but does not accept the strictness flags, so it is refused like 6. Upgrade ParaTest to 7 or later, or remove it to run with PHPUnit alone.

ParaTest takes one path. A `-p` run names one path and passes it as is; if more than one path is given, the lane fails with a message saying so instead of printing ParaTest's "Too many arguments" usage error.

## PHPUnit and PHPStan

The `phpstan-phpunit` extension is bundled with php-qa-ci and auto-loaded via the extension installer. This allows you to properly use mocks with PHPUnit tests and keep PHPStan happy.

Read the [PHPQA PHPStan docs](./phpstan.md) for more information.

## How the lane runs

The lane is `LTS\PHPQA\Pipeline\Lane\PhpunitTool` (identifier `phpqaci.phpunit`); the argv it builds lives in `PhpunitArguments` so every mode is unit-tested without running anything.

1. A missing `tests/bootstrap.php` is seeded with a documented placeholder, and `var/qa/phpunit_logs/coverage-xml` is removed, in every mode and before anything can fail, so any coverage Infection finds there afterwards was written by this run's PHPUnit.
2. The project's `vendor/bin/phpunit` is probed for its major version; `vendor/bin/paratest` is used instead when installed (its `--help` is probed first, see [Paratest](#paratest)).
3. With coverage on, PHP runs with the [coverage driver](../configuration.md#coverage-driver) set up (so Infection can reuse the result): for pcov, `-d pcov.enabled=1 -d pcov.directory=<project root> -d pcov.exclude=<its vendor/>` and `XDEBUG_MODE=off`, handed to ParaTest's workers with `--passthru-php`; for Xdebug, `XDEBUG_MODE=coverage`. Otherwise Xdebug is stripped and `XDEBUG_MODE=off`. `phpUnitQuickTests` is passed through as `1`/`0`.
4. Flags: `--strict-global-state --fail-on-risky --fail-on-warning --log-junit`, the PHPUnit 10+ `--display-*` flags, then the mode flags (iterative, no-coverage, coverage in CI, coverage interactively) and the `-p` paths.
5. An absent or empty junit log ("no tests have been run") fails the lane. Both `phpunit.junit.xml` and `phpunit.log` are archived under `var/qa/phpunit_logs`, and the `Tests: … Assertions: …` summary line is echoed.
6. Exit 0 passes, 1 and 2 fail (retried interactively), anything higher is a crash: the suite is re-run once with `--debug` for diagnosis and never retried.

## How to fix a failure

The lane prints PHPUnit's own report, and keeps the junit log and the full output under
`var/qa/phpunit_logs`. Work from the first failure listed:

- **A failing assertion**: decide which side is wrong. If the code is wrong, fix the code. If the
  expectation is out of date because the behaviour changed on purpose, change the expectation
  to the new behaviour, stated exactly; never widen it (`assertStringContainsString` in place of
  `assertSame`, a removed assertion) until it passes, because that turns the test into one that
  cannot fail.
- **A risky test** (no assertions, unexpected output, global state changed): give the test a
  real assertion, or remove the output and restore the state it changes. `--fail-on-risky` makes
  these failures because a test that asserts nothing passes whatever the code does.
- **A warning or a deprecation**: fix its cause; `--fail-on-warning` is on for the same reason.
- **A crash** (exit above 2): the lane re-runs the suite with `--debug`; the last test it names
  before the fatal is the one to look at.

`vendor/bin/qa -t uniterate` re-runs the failing tests first and stops at the first error, which
is the quickest loop while working through a list.

## Infection

Another tool that runs your PHPUnit tests is Infection. This will only run if a coverage driver (pcov or Xdebug) is loaded and you have configured PHPUnit to generate coverage. Infection runs as a PHAR.

See the [PHPQA Infection docs](./infection.md) for more information.
