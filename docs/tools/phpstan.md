# PHPQA PHPStan

Full details of how PHPStan is used with PHPQA and how you can configure it for your projects.

PHPStan runs as a **PHAR** from `vendor-phar/phpstan.phar`. The `phpstan/phpstan` Composer package is in the `replace` section of `php-qa-ci`'s `composer.json`, so the PHAR is used instead of a Composer-installed binary.

## How the lane runs

**Identifier**: `phpqaci.phpstan`. Lane: [`PhpstanTool`](../../src/Pipeline/Lane/PhpstanTool.php).

- In the full pipeline, in the static analysis phase after the ignoreErrors justification check.
  Standalone: `vendor/bin/qa -t stan`; supports `-p <path>`.

- The resolved `phpstan.neon` (project override or shipped default) is wrapped in a generated
  `var/qa/phpstan_logs/phpstan-parallel.neon` that includes it and caps
  `parallel.maximumNumberOfProcesses` at half the CPU threads, the same figure Rector and
  Infection use. The lane prints the cap it applied.

- The wrapper's `scanDirectories` lets PHPStan read the config APIs of `phparkitect.phar` and
  `composer-dependency-analyser.phar`, which `qaConfig/` files name. They are unpacked into
  `var/qa/cache/phar-config-apis/`: PHPStan is given no `phar://` path but its own, because its
  forked workers would share that archive
  ([#86](https://github.com/LongTermSupport/php-qa-ci/issues/86)). An `excludePaths`
  (`analyseAndScan`) entry covering `var/` hides them.

- PHPStan's cache (its `tmpDir`) is `var/qa/cache/phpstan/`, and `var/qa/cache/phpstan-path/` for
  a `-p` run, set in the wrapper, so each checkout keeps its own and deleting `var/qa/` resets it.
  The two are apart because a `-p` run can leave entries that give a full run false findings
  ([#143](https://github.com/LongTermSupport/php-qa-ci/issues/143)); a `tmpDir` the project sets
  itself is shared by both. `-p` runs share theirs, so one can still mislead a later one; delete
  the directory if a `-p` finding does not appear in the full run. PHPStan's default, `/tmp/phpstan`, is shared by
  every checkout on the host, and a stale entry there can decide the verdict in another tree
  ([#123](https://github.com/LongTermSupport/php-qa-ci/issues/123)). `clear-result-cache` clears
  only part of the cache. A `tmpDir` the project's own `phpstan.neon`, or a file it includes, sets
  is used instead, and the lane prints which file sets it. The lane first follows the NEON
  `includes:` itself; when that finds no `tmpDir`, it asks PHPStan for the merged value with
  `phpstan.phar dump-parameters --json`, so a `tmpDir` behind an include only PHPStan can resolve
  (a path built from a `%parameter%` such as `%env.NAME%`, or a PHP config file) is kept too, and
  the lane prints the directory. Any value other than PHPStan's default, `%sysGetTempDir%/phpstan`,
  counts as the project's; a `tmpDir` set to exactly that default is replaced like an unset one.
  The dump runs with its own `TMPDIR` under `var/qa/cache/phpstan-dump-parameters/`, so it never
  writes to the shared system temp directory either. A `tmpDir` built from `%sysGetTempDir%` is
  therefore printed as resolved under that directory, while the analysis resolves it against the
  real one. The dump loads the configuration as the analysis does, so the project's
  `bootstrapFiles` run once for it as well, before the analysis. If the dump fails, the lane uses
  its own `tmpDir` and the analysis reports the broken configuration.

- **A `-p` run starts one PHPStan process when nothing has changed: the analysis.** The answers of
  `dump-parameters` and of `diagnose` (below) depend on the configuration, the phar and the PHP
  that runs it, not on the analysed path, and each costs a PHPStan start of one to two seconds.
  Every run that asks writes the answer to `var/qa/cache/phpstan-setup/`, keyed by a hash of
  everything the answer rests on, and a `-p` run whose key matches reuses it
  ([#219](https://github.com/LongTermSupport/php-qa-ci/issues/219)). The key covers the bytes of
  `phpstan.phar`; every NEON file in the `includes:` chain and in the configs
  `phpstan/extension-installer` adds; the `--autoload-file` the dump is given; the lane's wrapper;
  every file under `vendor-phar/turbo-ext/` and its manifest; and the PHP that runs PHPStan, asked
  about itself in one short `php -r` (its binary and every ini file it loads, by content, its
  version, thread safety and platform, whether Turbo is already loaded, and `PHPRC`,
  `PHP_INI_SCAN_DIR` and `BLACKFIRE_AGENT_SOCKET`). A change to any of them is a miss, and
  PHPStan is asked again. A config that reads the environment (`%env.NAME%`), includes a PHP
  config file, or has an include the lane cannot follow is never cached. A run without `-p`
  always asks and rewrites the cache, so the cost stays out of the edit-time lint while a full run
  still gets fresh answers. Deleting `var/qa/` resets it.

- Each path given to `withIgnoredPaths()` in `qaConfig/qa.php` is written into the wrapper as an
  `excludePaths.analyse` entry, absolute and optional (`(?)`), so a fixture's deliberate
  violations are never reported and the project does not repeat the path in its own
  `phpstan.neon`. It is `analyse` rather than `analyseAndScan`: analysed code may still reference
  a class declared under an ignored path, and PHPStan still discovers it there. A `-p` run whose
  path lies wholly under an ignored path is skipped, since PHPStan would otherwise stop at "No
  files found to analyse".

- The phar runs without Xdebug as `analyse <paths> -c <wrapper>`, with `--no-progress` in CI.

- **Text mode**: PHPStan runs with `--error-format=table`, whatever `errorFormat` the project's
  config sets, because the verdict is read from the table's summary line. The output is streamed
  and written to `var/qa/phpstan_logs/phpstan.log`, and a timestamped copy is archived (last ten
  kept per full-suite or per-path pattern). An exit 1 whose output ends with PHPStan's
  `[ERROR] Found N errors` line (`Found 1000+ errors` past the table's limit) means errors were found: the lane fails
  with the identifier trailer, and when the output mentions
  `alreadyNarrowedType`, `alwaysTrue`, `alwaysFalse` or `impossibleCheck` it first prints a note
  explaining that such an error is usually a tautology left behind by stronger types, to be
  deleted rather than silenced. Every other failing exit is a crash:

  - an exit above 1;
  - an exit 1 where PHPStan reports "Result is incomplete because of severe errors": it abandoned
    the analysis on internal errors and dropped every real finding;
  - an exit 1 with no findings reported, which is an error before any analysis, such as a config
    error, a missing bootstrap file or a rule class that cannot be loaded.

  For a crash the lane says so, runs PHPStan again with `--debug -v` so the fatal that stopped it
  is visible, and is never retried.

- **`--json` mode** (`vendor/bin/qa --json -t stan`): PHPStan runs with `--error-format=json`,
  the report is written to `var/qa/phpstan_logs/phpstan.json`, archived, and printed unchanged on
  the real stdout while every other line goes to stderr. Exit 1 fails when the report counts
  errors. Any other failing exit crashes: above 1, an incomplete result, or no report at all.
  A crash adds the line `PHPStan reached no verdict: <reason>` to stderr, because the report
  alone cannot always show it: a dead worker leaves one top-level error that reads like any other.
  Nothing is re-run.

- **Agent mode** (`vendor/bin/qa --agent-mode -t stan -p src/Kernel.php`): the same
  `--error-format=json` report, turned into one JSON file per analysed source file under
  `var/qa/phpstan-file-reports/`, with stdout held to a count, a report path and an
  instruction. The lane is the only one that supports it. See
  [Agent Mode](../agent-mode.md) for the schema, the exit codes and the hook wiring.

## PHPStan Turbo

Turbo is PHPStan's native extension. With it loaded, PHPStan runs some of its analysis in compiled
code. `phpstan.phar` loads it from `vendor-phar/turbo-ext/<platform>/` beside itself, where it
needs two files: the binary for the PHP version and the platform's shared core
(`phpstan_turbo_core.so`). With no binary, or a binary without its core, the phar runs without
Turbo, silently. It loads any binary it finds beside its core, including one built for another
PHPStan release, but activates it only when the binary's extension version is the one the phar
expects; `php vendor-phar/phpstan.phar diagnose` reports one that is not as `inactive`.

- **Installed on every `composer install` and `composer update`.** `bin/turbo-install` downloads
  the binary and core built for the host: its OS, CPU, C library, PHP minor version and thread
  safety. In a consuming project the php-qa-ci Composer plugin runs it; in php-qa-ci itself
  `scripts/tool-install.bash` does.
- **Pinned by digest.** `vendor-phar/turbo-ext.json` records the SHA-256 of every Linux and macOS
  file in the `turbo-ext/` directory of the
  [phpstan/phpstan](https://github.com/phpstan/phpstan) tag matching the shipped phar. A download
  whose digest differs is refused and nothing is installed. A failed download is only a warning:
  PHPStan still runs, without Turbo, and the next install tries again. Any other failure exits
  non-zero, and its `ERROR:` line is followed by what it left, judged against the `.source` stamp
  an install writes beside the binary once it has verified and placed both files. It says one of
  three things. With no binary beside its core, PHPStan runs without Turbo. A binary and core that
  match the digests in their stamp are a pair an install verified: `phpstan.phar` loads the
  binary, and activates it when its extension version is the one the phar expects, since a stamp
  records files and digests rather than a release. Any other pair gets a `WARNING:` that
  `phpstan.phar` may still load the binary named there, which the install could not vouch for;
  delete that binary to run without Turbo. When the binary, its core or the stamp cannot be read,
  the warning ends with the reason. An
  install killed by a signal (an out-of-memory kill, say) never reaches that line, so the
  Composer plugin, and `scripts/tool-install.bash` in php-qa-ci itself, then run
  `bin/turbo-install state`, a read-only check of the same thing. The plugin relays its answer,
  with PHP's own warnings sent to stderr so they are not taken for it. If the check fails too,
  both say what the install left is unknown and give the command to run, and the script still
  exits with the installer's status.
- **Kept in step with the phar.** The maintainer update that moves `phpstan.phar` regenerates the
  manifest. A run refuses to start when the manifest is missing or names another PHPStan version
  (see [PHAR verification](../pipeline.md#2-preparation)).
- **Hosts without a build** (Windows, an Intel Mac, a ZTS PHP on macOS, a debug PHP) run PHPStan without
  Turbo, as before. The install says so.
- **Chosen for the PHP that runs PHPStan.** The install and the lanes ask that PHP for its platform:
  `PHP_QA_CI_PHP_EXECUTABLE`, or else `php` on the `PATH`. Set the variable for `composer install`
  too when it names another PHP.

**Effect, measured on this repository** (PHPStan 2.3.0, PHP 8.5, Linux x86_64, cold result
cache, three interleaved runs each way): wall time about 20 s without Turbo and about 9 s with
it; peak worker memory about 6% higher; identical findings. A project already close to its memory
limit (4G by default, see `withMemoryLimit()`) may need a little more.

**Every text-mode run says whether Turbo is running**, from the phar's own `diagnose`, before it
analyses:

- `PHPStan Turbo: enabled (version …)`.
- `PHPStan Turbo: not loaded here, loaded by the restart an analyse run performs`: PHPStan 2.3.2
  and later, whose `diagnose` never restarts and so cannot say "enabled". It counts as running when
  `diagnose` names a worker binary; that the restart then loads it is PHPStan's behaviour, which
  `diagnose` does not prove.
- `PHPStan Turbo: NOT RUNNING, though php-qa-ci ships a build for this host`, with PHPStan's
  reasons and the fix (run `turbo-install`). This is a missing, stale or unloadable binary on a
  host the manifest pins a build for. The run's outcome is still the analysis's own.
- `PHPStan Turbo: not running; upstream publishes no build for this host`: the expected fallback.

**A binary that is not the pinned one is named too.** `vendor-phar/turbo-ext/` is untracked and
installed per checkout, so a PHPStan update leaves a checkout holding the previous release's
binary, which PHPStan reports only as a NOTE before running without Turbo (about 21 s against 3 s
in one measurement). The `.source` stamp cannot show it, because it records what the install
fetched, not what `vendor-phar/turbo-ext.json` pins now. When the host is one the manifest pins a
build for, and the installed binary or core is missing or its SHA-256 differs from the pin, the
text-mode PHPStan lane and the Rector lane each print one line:

```text
PHPStan Turbo: vendor-phar/turbo-ext/<platform>/<binary> is stale, its SHA-256 differs from the one vendor-phar/turbo-ext.json pins. PHPStan and Rector run without Turbo, and slower. Refresh it with: php bin/turbo-install
```

(`is missing.` when the file is absent, which is also what a fresh worktree shows before its first
install.) Rector's workers load Turbo only from that directory, so they run without it silently.
The line is a warning: it does not change a lane's verdict, and a host the manifest pins no build
for prints nothing. `php bin/turbo-install state` runs the same check and exits 3 with the line
when the binary is stale or missing, or when the check cannot be made; the Composer plugin and `scripts/tool-install.bash` treat that
as an answer, not a failed check. Failing a lane on a stale Turbo is not done; whether to is an
Owner decision.

`--json` and agent mode do not ask, so their single-path runs pay no extra PHPStan start (about
a second). A text-mode `-p` run reuses the last answer while nothing it rests on has changed (see
[How the lane runs](#how-the-lane-runs)). To ask by hand:

```bash
php vendor/lts/php-qa-ci/vendor-phar/phpstan.phar diagnose
```

### Defence Before Fix record: what an install left, judged without its stamp

Recorded here because the class has no rule, so no rule page, and the work had no plan folder
([#279](https://github.com/LongTermSupport/php-qa-ci/issues/279)).

- **Class**: a report about files on disk that ignores the record vouching for them. Before
  #279, the line saying what a failed or killed Turbo install left warned about, and advised
  deleting, any binary beside its core, including a pair whose `.source` stamp records it.
- **Hazard**: the report advises destroying a verified install, and Turbo is lost for nothing.
- **Search, technique 1 (the tokens)**: `STAMP_SUFFIX`, `.source`, `installedStamp`, `hash_file`
  and `sha256` across `src/` and `bin/`. Only `TurboInstaller` reads a stamp. The other digests
  key a cache (`PharUnpacker`, `PhpstanSetupKey`) or pin a download (`TurboManifest`), and none
  of them reports on files a person might delete.
- **Search, technique 2 (the consumers)**: every message that tells a person to delete or remove
  something (`Delete it`, `Remove it`, `remove the entry`). Each was read for whether it judges
  files that a record vouches for. Only the Turbo warning does. `PharUnpacker`'s "Remove it by
  hand" names a directory it failed to remove, and the rest are configuration advice.
- **Detector**: none, so this is a toolchain gap. Which record vouches for which files
  (`<binary>.source` for the binary and its core) is a fact of this domain, and so is whether a
  line is a report about those files. No AST or type carries either fact. A rule keyed on these
  names would catch only this instance, and a rule on "a warning after `is_file()`" would report
  code without the hazard.
- **Next wider rule, not built**: "a message advising deletion consults a stamp". It was not built
  for the same reason: the search found no second instance, and the rule could not tell a
  vouching record from any other file.
- **Pinned by**: `TurboInstallerTest`. It covers:
  - a stamped pair, a pair from an earlier release and an unstamped pair;
  - a pair that differs from its stamp in its binary or its core;
  - an unreadable binary, core or stamp.

## How to fix a failure

Each error names its file, line and identifier. Look the identifier up before changing anything:
`vendor/bin/rule-doc <identifier>` prints its page, offline, with the construction to write
instead. That covers every identifier the shipped toolchain prints:

- a `phpqaci.*` identifier is one of this package's rules;
- PHPStan's own and its first-party extensions' (`argument.type`, `phpunit.assertEmpty`) come
  from PHPStan's own pages, carried in `vendor-docs/phpstan/` alongside the shipped phar;
- the type-coverage extension's come from [pages this package writes](../phpstan-extension-rules/README.md),
  because that extension publishes none.

An identifier from an extension php-qa-ci does not ship resolves to none of these, and
`rule-doc` names `https://phpstan.org/error-identifiers/` instead.

Then change the code so the error has nothing to report: declare the type the value really
has, narrow it with a check where it enters (a parameter, a decoded payload, a `mixed` return),
or delete a condition that the types have already made always true. The tips at the end of this
page cover the frequent cases. An `ignoreErrors` entry is a recorded owner decision with its own
justification, described under "Suppressing Errors", not a way to make a change pass.

## Configuration

Default configuration is in [configDefaults/generic/phpstan.neon](./../../configDefaults/generic/phpstan.neon).

The default level is `max`.

To override the configuration, copy it to `{project-root}/qaConfig/phpstan.neon`.

Specifying paths can be a little bit tricky. You can have a look at the [qaConfig/phpstan.neon](./../../qaConfig/phpstan.neon) override file for the PHPQA project itself for an example.

### Extending Default Config

You can use the standard config as a base:

```neon
includes:
    - ../vendor/lts/php-qa-ci/configDefaults/generic/phpstan.neon
```

### Bootstrap

In the configuration you might want to specify a [PHP bootstrap file](https://github.com/phpstan/phpstan#bootstrap-file) to initialise your code.

If you place your `phpstan-bootstrap.php` in `{project-root}/tests/phpstan-bootstrap.php`, the neon file should look like:

```neon
parameters:
    bootstrap: ../tests/phpstan-bootstrap.php
```

## Bundled Extensions

PHP-QA-CI bundles these PHPStan extensions as Composer dependencies (auto-loaded via the PHPStan extension installer):

- **[phpstan-strict-rules](https://github.com/phpstan/phpstan-strict-rules)** -- Additional strict type-checking rules
- **[phpstan-phpunit](https://github.com/phpstan/phpstan-phpunit)** -- PHPUnit-aware analysis, including proper mock object support
- **[phpstan-deprecation-rules](https://github.com/phpstan/phpstan-deprecation-rules)** -- Reports calls to anything marked `@deprecated`
- **[type-coverage](https://github.com/TomasVotruba/type-coverage)** -- Measures the share of declarations carrying a native type. Off until you set a floor, see below

These are configured and loaded automatically. You do not need to install or configure them separately.

### Type coverage

Level max already demands a type on every new declaration. Type coverage answers a different
question: on a codebase that is *not* there yet, how much of it is typed, and is that share
going up? It is a ratchet, not a gate, so every floor is off until you set one:

```php
// qaConfig/qa.php
return static fn (QaConfigBuilder $qa): QaConfigBuilder => $qa
    ->withTypeCoverageFloors(returnType: 65, paramType: 70, propertyType: 80, constantType: 90);
```

Each argument is a percentage and each is optional; an omitted one is not measured at all. Raise
them as you earn them. The identifiers, for `ignoreErrors` and for `rule-doc`, are
`typeCoverage.returnTypeCoverage`, `typeCoverage.paramTypeCoverage`,
`typeCoverage.propertyTypeCoverage` and `typeCoverage.constantTypeCoverage`.

**It does nothing in a `-p` run, deliberately.** A percentage measured over one directory is not
the project's coverage, so the extension refuses to report unless the whole configured project
is being analysed. `vendor/bin/qa -t stan -p src/Domain` will therefore never show a coverage
error, whatever the floors say. Use a full run to check them.

There is no floor for files declaring `strict_types`: the extension no longer measures it, and
the `phpStrictTypes` lane requires the declaration in every file.

## Custom PHPStan Rules

PHP-QA-CI ships custom PHPStan rules that are auto-loaded via the extension installer (defined in `rules-default.neon`):

- **ForbidMockingFinalClassRule** -- Prevents mocking of final classes in tests
- **ForbidAllowMockWithoutExpectationsRule** -- Bans `#[AllowMockObjectsWithoutExpectations]` attribute
- **ForbidDangerousFunctionsRule** -- Bans exec/eval/unserialize and similar unsafe functions
- **ForbidEmptyCatchBlockRule** -- Requires catch blocks to hold a statement
- **RequireDeclareStrictTypesRule** -- Requires `declare(strict_types=1)` in all PHP files
- **RequireSensitiveParameterAttributeRule** -- Requires `#[\SensitiveParameter]` on plaintext credential parameters (configurable name patterns / ignore substrings via the `phpqaciSensitiveParameter` parameters block)
- **RequireApiOrInternalTagRule** -- Package-type-aware: for a `type: library` project, every public class-like must be classified as exactly one of `@api` / `@internal`; no-ops for other package types. Generated/managed namespaces are exempt via the `phpqaciApiOrInternal.ignoredNamespacePrefixes` parameter. Full guidance (incl. the deliberate `@api`-vs-`@internal` judgement): [tools/requireApiOrInternal.md](requireApiOrInternal.md)
- **ApiMustNotExposeInternalRule** -- An `@api` class-like must not expose an `@internal` one from the same package through its public signature (keeps the `@api` promise honest)
- **ForbidNewDateTimeRule** -- Bans direct `new DateTime`; use `DateTimeImmutable`
- **ForbidEmptyLanguageConstructRule** -- Bans `empty()` (use explicit type-safe checks)
- **ForbidLooseComparisonRule** -- Bans `==` / `!=` (require strict `===` / `!==`)
- **ForbidDeprecatedSerializableRule** -- Bans the deprecated `Serializable` interface
- **ForbidNestedTernaryRule** -- Bans nested ternary expressions
- **RequireRuleIdentifierConstantRule** -- PHPStan rule classes must expose an identifier constant
- **ForbidHttpPrefixedEnvVarsRule** -- Bans a Symfony-consumed env var named `HTTP_*`, which Symfony refuses to read from `$_SERVER` so it resolves EMPTY in any CLI process. Reaches `config/` YAML and `.env` files itself; auto-skips on non-Symfony projects. Full guidance: [phpstan-rules/forbid-http-prefixed-env-vars.md](../phpstan-rules/forbid-http-prefixed-env-vars.md)
- **ForbidUnanchoredVendorSubstringCheckRule** -- Bans deciding project-versus-dependency with a bare `vendor/` substring check, which goes silent when the project itself sits under a `vendor/` path. Use `VendoredCodeDetector`. Full guidance: [phpstan-rules/forbid-unanchored-vendor-substring-check.md](../phpstan-rules/forbid-unanchored-vendor-substring-check.md)
- **ForbidUnanchoredTestsSubstringCheckRule** -- Bans deciding whether a file is test code with a bare `tests/` substring check, which makes every file test code when the project itself sits under a `tests/` path. Use `TestCodeDetector`. Full guidance: [phpstan-rules/forbid-unanchored-tests-substring-check.md](../phpstan-rules/forbid-unanchored-tests-substring-check.md)
- **ForbidPathWordSubstringCheckRule** -- Bans searching an absolute path for a bare word, such as `stripos($absPathRoot, 'Magento')`, which holds for any checkout under a directory carrying the word. Decide from what the project is. Full guidance: [phpstan-rules/forbid-path-word-substring-check.md](../phpstan-rules/forbid-path-word-substring-check.md)
- **ForbidUnanchoredNamespaceSubstringCheckRule** -- Bans deciding whether a class is in a namespace by finding a bare word such as `Generated` anywhere in its name, which also matches `App\GeneratedReports`. Compare whole namespace segments. Full guidance: [phpstan-rules/forbid-unanchored-namespace-substring-check.md](../phpstan-rules/forbid-unanchored-namespace-substring-check.md)
- **ForbidInlinePhpstanIgnoreRule** -- Bans inline `@phpstan-ignore` annotations. A suppression that is genuinely irreducible goes in `phpstan.neon` `ignoreErrors`, where it is visible in review; inline, it silences the finding at the one place nobody looks.
- **RequireProcessStopOnThrowRule** -- A Symfony `Process` started with `start()`, or run with a callback, sits in a `try` whose `finally` stops it, or a throw leaves the child running. Full guidance: [phpstan-rules/require-process-stop-on-throw.md](../phpstan-rules/require-process-stop-on-throw.md)
- **ForbidReleasedFreePortRule** -- A port is not read from a socket bound to port 0 and then closed: another process can take it before it is bound again. Full guidance: [phpstan-rules/forbid-released-free-port.md](../phpstan-rules/forbid-released-free-port.md)
- **ForbidSafeCallComparedToFalseRule** -- Bans comparing a `Safe\` function's result with `false` when its declared return type cannot be `false`, or testing it as a condition only its failure could make false. The `Safe\` form throws where the native one returned `false`, so the check is dead and the code throws on the case it was written for; Rector's Safe set makes the rewrite silently. Full guidance: [phpstan-rules/forbid-safe-call-compared-to-false.md](../phpstan-rules/forbid-safe-call-compared-to-false.md)
- **ForbidUnparsableReadAsEmptyRule** -- Bans answering a `json_validate()` failure with an empty array and nothing else, which reads as a document that declares nothing. Full guidance: [phpstan-rules/forbid-unparsable-read-as-empty.md](../phpstan-rules/forbid-unparsable-read-as-empty.md)

`rules-default.neon` is the single source of truth for the always-on set. Read the whole file
rather than just its `rules:` block: `ForbidMockingFinalClassRule`,
`ForbidHttpPrefixedEnvVarsRule`, `RequireSensitiveParameterAttributeRule`,
`RequireApiOrInternalTagRule` and `ApiMustNotExposeInternalRule` are registered further down as
tagged services. For the set that actually loads in a given project, ask the tool:
`vendor/bin/rules`.

**To look up a rule from a failure, use the [identifier index](../phpstan-rules/README.md).** PHPStan
prints an identifier such as `phpqaci.nullCoalescingFalse`, not a class name, and the index is keyed
on the identifier. The list above is organised by class name and is for reading, not for lookup.

Two commands ship for working with a single rule:

- `vendor/bin/rule-doc <identifier>` prints the rule's class, bundle and summary and, where one
  exists, its remediation page. Offline, from the installed package.
- `vendor/bin/phpstan-rule <identifier> <path>` runs PHPStan over one path with the project's own
  configuration and reports whether that one rule fired there, and where. Exit 0 for did not fire,
  1 for fired, and 2 when there is no answer: PHPStan produced no JSON report, or the lane said the
  run reached no verdict (an analysis abandoned on internal errors or a dead worker, a config
  error). Use it to prove a new rule sees what it should before trusting a
  green full run.

To list every defence active in the project — without running PHPStan — use
`vendor/bin/rules [project-root] [--json]`. It also lists each
[PHPArkitect rule](phpArkitect.md#which-rules-are-active). See the [identifier index](../phpstan-rules/README.md)
for the full description.

See the README "Configuring RequireSensitiveParameterAttributeRule" section for the full config keys and defaults.

> The codebase-wide "is `#[\SensitiveParameter]` used anywhere?" coverage check is deliberately NOT a PHPStan rule (rules are opt-in and cannot be relied on estate-wide). It ships as an always-on pipeline tool — see [tools/sensitiveParameterUsage.md](sensitiveParameterUsage.md).

Projects can add their own custom rules in addition to these defaults.

## Optional Rules

PHP-QA-CI ships additional opt-in rules split across two files, and the *Available optional
rules* table below lists every one of them under the file that declares it. A test holds the table
to both files, so it is the count:

- **`rules-optional.neon`** — the generic rules, suitable for any PHP project. Most are in its
  `rules:` block; the rest are registered as services (marked *(service)* in the table).
- **`rules-optional-symfony.neon`** — includes `rules-optional.neon` plus the Symfony/Doctrine-specific rules

These are **not** loaded automatically — you must enable them explicitly.

One further rule, **`ForbidMagicStringAssertionRule`**, ships but is **not part of
either bundle** — it is experimental and high-noise (see *Experimental rules*
below). Cherry-pick it only for a deliberate one-off magic-string cleanup sweep.

### Symfony projects: include the Symfony set

```neon
includes:
    - ../vendor/lts/php-qa-ci/configDefaults/generic/phpstan.neon
    - ../vendor/lts/php-qa-ci/rules-optional-symfony.neon
```

This includes all generic rules plus `ForbidHeaderInjectionRule`, `RequireCronIntervalInDescriptionRule`, and `RequireExplicitDIAttributeRule`. When new rules are added you get them automatically on upgrade.

### Generic PHP projects: include the generic set

```neon
includes:
    - ../vendor/lts/php-qa-ci/configDefaults/generic/phpstan.neon
    - ../vendor/lts/php-qa-ci/rules-optional.neon
```

### Cherry-pick individual rules

Copy only the rules you want into your `qaConfig/phpstan.neon`. You retain full control but must add new rules manually as they are released:

```neon
includes:
    - ../vendor/lts/php-qa-ci/configDefaults/generic/phpstan.neon

rules:
    # Bans `?? ''` — almost always a logic error
    - LTS\PHPQA\PHPStan\Rules\ForbidNullCoalescingEmptyStringRule
    # Bans `?? false` — use explicit null checks instead
    - LTS\PHPQA\PHPStan\Rules\ForbidNullCoalescingFalseRule
    # catch blocks must reference the caught exception (stricter than ForbidEmptyCatchBlockRule)
    - LTS\PHPQA\PHPStan\Rules\ForbidSilentCatchRule
    # Service classes must be declared as "final readonly class"
    - LTS\PHPQA\PHPStan\Rules\RequireReadonlyServiceRule
    # A method/function's LAST array param annotated @param list<T> (any param count)
    # should use variadic syntax instead
    - LTS\PHPQA\PHPStan\Rules\RequireVariadicOverArrayParameterRule
    # A scalar @param/@return typed as a docblock literal set ('a'|'b', 0|1) is an undeclared enum
    - LTS\PHPQA\PHPStan\Rules\RequireEnumOverLiteralUnionRule
    # Symfony: blocks user input passed directly into HTTP response headers
    - LTS\PHPQA\PHPStan\Rules\ForbidHeaderInjectionRule
    # Symfony Console: cron commands must include interval in description
    - LTS\PHPQA\PHPStan\Rules\RequireCronIntervalInDescriptionRule
    # Symfony DI: services must declare DI attributes explicitly (#[Autowire] etc.)
    - LTS\PHPQA\PHPStan\Rules\RequireExplicitDIAttributeRule
```

### Available optional rules

| Rule                                      | File                            | What it catches                                                                                      |
| ----------------------------------------- | ------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `ForbidNullCoalescingEmptyStringRule`     | `rules-optional.neon`           | `$x ?? ''` — almost always a logic bug                                                               |
| `ForbidNullCoalescingFalseRule`           | `rules-optional.neon`           | `$x ?? false` — use explicit null checks                                                             |
| `ForbidSilentCatchRule`                   | `rules-optional.neon`           | `catch` blocks that ignore the caught exception                                                      |
| `RequireReadonlyServiceRule`              | `rules-optional.neon`           | Service classes not declared `final readonly`                                                        |
| `RequireVariadicOverArrayParameterRule`   | `rules-optional.neon`           | The LAST param, any param count, declared `array` and docblock-typed as a list — use variadic syntax |
| `RequireEnumOverLiteralUnionRule`         | `rules-optional.neon`           | A scalar `@param`/`@return` typed `'a'\|'b'` or `0\|1` — declare a backed enum                       |
| `ForbidUnvalidatedRegexPatternRule`       | `rules-optional.neon`           | A `preg_*` pattern the code does not own, compiled where a bad one is not reported by name           |
| `ForbidPhpWarningsInCapturedOutputRule`   | `rules-optional.neon`           | PHP run with its output captured without `-d display_errors=stderr`, so a warning lands in the value |
| `ForbidNumericStringArrayKeyRule`         | `rules-optional.neon`           | An array keyed by a string that may be all digits, which PHP makes an int, taken as string-keyed     |
| `ForbidRepeatedStringLiteralRule`         | `rules-optional.neon`           | A string literal written three or more times in one class is an undeclared constant                  |
| `RequireConsistentMemberDocsRule`         | `rules-optional.neon`           | A class documents every constant or none, and every property or none                                 |
| `ForbidAmbiguousArrayDocRule`             | `rules-optional.neon`           | A docblock type `T[]` or `array<T>`, which states no keys — write `list<T>` or `array<K, V>`         |
| `ForbidInsecureFunctionsRule`             | `rules-optional.neon`           | Broken hashes, predictable randomness and the unparameterised MySQL query functions                  |
| `ForbidDebugOutputFunctionsRule`          | `rules-optional.neon`           | `var_dump`, `print_r` and `var_export` left printing; the return-string forms are allowed            |
| `ForbidProcessStreamRule`                 | `rules-optional.neon`           | `STDIN`, `STDOUT`, `STDERR` and the like inside a class or function — take the stream as a parameter |
| `ForbidUnisolatedGitProcessRule`          | `rules-optional.neon`           | A test that runs git without `GIT_CONFIG_GLOBAL` and `GIT_CONFIG_NOSYSTEM` set                       |
| `ForbidUnhandledProcessSignalRule`        | `rules-optional.neon`           | `Process::run()`, `mustRun()` or `wait()` with no catch of `ProcessSignaledException`                |
| `ForbidBuildConstantTypeDependentUseRule` | `rules-optional.neon`           | `PHP_ZTS` or `PHP_DEBUG` compared strictly or made a string — a bool or an int by PHP version        |
| `ForbidHandFormattedExitCodeRule`         | `rules-optional.neon`           | A child's exit code put into text by hand — use `describeExit()`                                     |
| `ForbidRegexReadingNamespaceRule`         | `rules-optional.neon`           | A `preg_*` pattern that reads a namespace declaration — read it with the parser                      |
| `FactorySealedRule`                       | `rules-optional.neon` (service) | A class marked with a sealing attribute may be constructed only by its factory                       |
| `ForbidDeprecatedPhpunitMethodRule`       | `rules-optional.neon` (service) | Calls to a method deprecated by the installed PHPUnit                                                |
| `ForbidUnautoloadableClassReferenceRule`  | `rules-optional.neon` (service) | A reference from another file to a class not declared where its autoloader looks for it              |
| `ForbidHeaderInjectionRule`               | `rules-optional-symfony.neon`   | User input passed directly to HTTP headers                                                           |
| `RequireCronIntervalInDescriptionRule`    | `rules-optional-symfony.neon`   | Symfony cron commands missing interval in description                                                |
| `RequireExplicitDIAttributeRule`          | `rules-optional-symfony.neon`   | Symfony services without explicit DI attributes                                                      |
| `ForbidServerOnlyEnvVarInTestRule`        | `rules-optional-symfony.neon`   | A test setting `$_SERVER['NAME']` with no `$_ENV['NAME']`, which an exported variable overrides      |

### Experimental rules (not in any bundle)

`ForbidMagicStringAssertionRule` flags test assertions that pin an identifier-like
string against a plain `string` (e.g. `assertSame('active', $x)`), on the theory
the value should be a backed enum. The idea is sound — a test pinning a magic
string is often a sign the value should be an enum (push type safety left; once it
is an enum the assertion becomes redundant and `alreadyNarrowedType` flags it). In
practice it is **high-noise**: it cannot distinguish a should-be-enum value from a
wire-contract key (`cf_*`), fixture data, an id, or a param/type name — all
identifier-like tokens. It is therefore a manual cleanup aid (cherry-pick it for a
one-off sweep and eyeball the hits), **not** a CI gate. The durable form of the
principle is guidance: *"don't bridge magic-string uncertainty with a test — model
the closed set as a backed enum."*

## Strict Rules

The strict rules are brought in as a dependency and configured by default.

PHPQA uses the PHPStan extension loader. If you need to disable specific strict rules, you will need to ignore specific rule failures rather than trying to disable the strict rule set.

See [the main PHPStan strict rules docs](https://github.com/phpstan/phpstan-strict-rules) for more information.

## Suppressing Errors

[Here](https://github.com/phpstan/phpstan#ignore-error-messages-with-regular-expressions) you can read more about how to ignore errors by modifying `phpstan.neon`.

`ignoreErrors` in `qaConfig/phpstan.neon` is the project's record of the exceptions it has decided
to keep, and the pipeline reads it as one. Every entry must be immediately preceded by a comment
that names the hazard the rule would report there and why that is acceptable at that path. The
`phpstanIgnoreJustification` lane (`bin/qa -t pij`) fails on an entry with no comment, a comment
too short to name a hazard and a scope, or a phrase that would fit any entry unchanged (`legacy`,
`needed for now`, `false positive` and the like). The check cannot tell whether a sentence is true;
that is the reviewer's judgement, which is why the entries are kept in one file where a vacuous
reason sits next to its neighbours.

The record is `qaConfig/phpstan.neon` **and every file it reaches through `includes:`**, because an
entry in an included file suppresses findings just the same. A generated baseline
(`phpstan --generate-baseline`) is therefore not a way round it: its entries carry no comments and
fail like any other. The lane also fails when part of the chain cannot be read:

- an entry written inline (`ignoreErrors: ['#...#']`), which leaves no line for its comment;
- an include that does not exist, or that uses a `%parameter%` other than
  `%currentWorkingDirectory%`. PHPStan's own configuration is not followed: an include under
  `%rootDir%`, or inside an archive named `phpstan.phar` (the documented
  `phar://phpstan.phar/conf/bleedingEdge.neon` included). A `phar://` include into any other
  archive is project configuration like any other file: it is read when the archive opens, and
  is a failure when it does not;
- a `.php` include that sets `ignoreErrors` or `includes`, since PHP has no place for the comment.

Inline ignore comments are forbidden by the default tier's `phpqaci.inlinePhpstanIgnore`. Behind
it, `rules-default.neon` turns on PHPStan's `reportIgnoresWithoutComments`, so where a project
has excluded that rule for a path, an inline ignore still has to name its identifier and give a
reason in parentheses (`ignore.noComment`, `ignore.allLineErrors` otherwise).

```neon
parameters:
    ignoreErrors:
        # The generated API client references a class that exists only at runtime in the
        # consuming application; scoped to the generated directory, which is never edited.
        -
            identifier: class.notFound
            path: ../src/Generated/*
```

## Mock Objects in Tests

The bundled `phpstan-phpunit` extension handles PHPUnit mock objects automatically. Without it, PHPStan gets confused by mock objects:

```text
 ------ ------------------------------------------------------------------------------------------
  Line   Path/To/Class.php
 ------ ------------------------------------------------------------------------------------------
  20     Parameter #1 $logger of class Path\To\AnotherClass constructor expects
         Psr\Log\LoggerInterface, PHPUnit\Framework\MockObject\MockObject given.
 ------ ------------------------------------------------------------------------------------------
```

Since `phpstan-phpunit` is bundled, this is handled out of the box. See the [phpstan-phpunit documentation](https://github.com/phpstan/phpstan-phpunit#how-to-document-mock-objects-in-phpdocs) for how to document mock objects in your tests.

## Tips for Resolving Issues

### Can't use `empty()`

You should not use `empty()`. Instead, use more type-safe comparisons:

```php
<?php
$maybeEmptyArray = getMaybeEmptyArray();
if ([] === $maybeEmptyArray) {
    throw new \RuntimeException('the array is empty');
}
```

### Type Can Be False or Otherwise Uncertain

You need to be more explicit about the type you are dealing with. Check for false and handle it as an exception:

```php
<?php
$contents = \file_get_contents('/path/to/file');
if (false === $contents) {
    throw new \RuntimeException('Failed getting file contents');
}
// now work with $contents as a string
```

Note: if you are using `thecodingmachine/safe` (which the Rector safe-functions stage will convert you to), these functions throw exceptions instead of returning false, eliminating this class of issue.

### Only Booleans Allowed in `if` Conditions

This means you need to do something explicitly boolean, generally involving `===`:

```php
<?php
$subject = 'string containing pattern';
if (1 === \preg_match('%pa[t]{2}ern%', $subject)) {
    echo 'it matches';
}
```

### PHPUnit Dynamic Call to Static Method

The convention is often to use `$this->assertSame`, but `assertSame` is a static method. You should use `self::assertSame`.

Generally you can fix this in bulk by finding `$this->assert` and replacing with `self::assert`.

### Missing Type Hints

First try to declare a real PHP type hint. If you cannot (e.g., the type is mixed, or you are extending a third-party class), use PHPDoc annotations:

```php
<?php

/**
 * @param string $realPath
 *
 * @return \SplHeap<\SplFileInfo>
 */
private function getDirectoryIterator(string $realPath): \SplHeap
{
    // ...
}
```
