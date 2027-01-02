# php-qa-ci

php-qa-ci is the PHP reference toolchain for
[Defence Before Fix](https://defence-before-fix.github.io/): a QA pipeline consumers install, whose
entry point `bin/qa` is PHP and whose every lane is a class under `src/Pipeline/`, plus the rule
bundle, the stable identifiers, `bin/rules`, `bin/rule-doc`, `bin/phpstan-rule` and the
justification lane the method requires. This file holds the binding floor, the generated list of
active defences and a map to everything else. The depth is one link away: open the linked
document before acting on its topic.

## Binding floor

<!-- binding-floor: each bullet cites its canon -->

- **Knowledge & memory** (canonical here): never write to the harness memory store
  (`~/.claude/projects/*/memory/`); auto memory is off in `.claude/settings.json`. Durable
  knowledge goes in `CLAUDE/*.md` and work records in `CLAUDE/Plan/`, tracked in-repo and clean
  of secrets.
- **Defence Before Fix**: found a defect? Do not fix it yet; build the detector for its class
  first. A new check is a defence: a stable identifier, a page stating the correct construction,
  an entry in the identifier index `docs/phpstan-rules/README.md` and a place in `bin/rules`. A suppression, a baseline or a
  narrowing is an Owner decision, never a silent edit; a gap found is closed, not accepted.
  [CLAUDE/DefenceBeforeFix.md](CLAUDE/DefenceBeforeFix.md); lane or assertion:
  [CLAUDE/tool-boundaries.md](CLAUDE/tool-boundaries.md)
- **Segfaults halt**: any segfault (exit 139, or a `segfault at …` line in the host's kernel log,
  even under a command that reported success) is never retried past: halt → debug → file →
  defend. [CLAUDE/segfault-policy.md](CLAUDE/segfault-policy.md)
- **Releases come from the changelog**: never choose a version or cut a tag by hand. A change a
  consumer receives carries an `## Unreleased` entry, or a `Changelog: none — <reason>` trailer
  when no consumer could notice it; a green push to `php8.5` opens the release pull request.
  [CLAUDE/releases.md](CLAUDE/releases.md)
- **Tools stay current** (Owner decision): at the start and end of every session, check for an
  open update pull request, an `update-deps-failure` issue and any open issue with no reply yet.
  Merge a green update PR after a fresh sub-agent's verification (a standing authorisation); fix
  a red one under Defence Before Fix. [CLAUDE/tool-currency.md](CLAUDE/tool-currency.md)
- **Issue loop**: the `HOOKS_DAEMON_HOSTNAME=github-softwaredev-lifecycle-unattended` session runs `scripts/issue-monitor` and
  works each issue from an approved author to a merged pull request; the approved authors are
  listed once, in `.claude/hooks-daemon.yaml`. [CLAUDE/issue-sdlc.md](CLAUDE/issue-sdlc.md)
- **Release lines** (Owner decision): every change is made on `php8.5`. `php8.4` takes a bug fix
  only when a `php8.4` project reports it (#36 the single exception); `php8.3` is dead. An issue
  states the release line it was found on. [CLAUDE/release-lines.md](CLAUDE/release-lines.md)
- **Pre-push gate**: the pre-push battery is mandatory, and pushing `php8.5` deploys to
  production. Before an agent merges a pull request unreviewed, a separate sub-agent verifies it.
  [CLAUDE/prepush-verification.md](CLAUDE/prepush-verification.md), [CLAUDE/pr-verification.md](CLAUDE/pr-verification.md)
- **Writable by default**: the working default is writable, so the fixers fix; reproduce a CI
  failure with `QA_READONLY=1`, not `CI=true`. [CLAUDE/prepush-verification.md](CLAUDE/prepush-verification.md)
- **Dogfooding**: from a consumer's `vendor/lts/php-qa-ci/` (often a real git checkout), edit and
  commit in place, and pass php-qa-ci's own pre-push battery before any push.
  [CLAUDE/dogfooding.md](CLAUDE/dogfooding.md)
- **Bash is for invocation, PHP is for logic** (Owner ruling): real logic goes in a class under
  `src/` with a thin `bin/` entry point, never in a Bash script. [CLAUDE/architecture.md](CLAUDE/architecture.md)
- **Not a tool proxy** (Owner ruling): `bin/qa` takes a tool and a path and enforces one standard
  configuration per tool; never add pass-through tool flags.
  [CLAUDE/architecture.md](CLAUDE/architecture.md#the-pipeline-is-not-a-tool-proxy-owner-ruling)

<!-- phpqaci-active-defences:start -->

## php-qa-ci — Active defences

Generated from this project's active configuration by `rules --write-agent-summary`; do not
edit. Each line is a standing rule the pipeline enforces; `rule-doc <identifier>` (Composer bin
dir) prints its page offline.

- `phpqaci.dangerousFunctions` — No exec/eval/unserialize and similar (`docs/phpstan-rules/forbid-dangerous-functions.md`)
- `phpqaci.emptyCatchBlock` — A catch block must do something (`docs/phpstan-rules/forbid-empty-catch-block.md`)
- `phpqaci.missingStrictTypes` — `declare(strict_types=1)` in every file (`docs/phpstan-rules/require-declare-strict-types.md`)
- `phpqaci.forbiddenAttribute` — No `#[AllowMockObjectsWithoutExpectations]` (`docs/phpstan-rules/forbid-allow-mock-without-expectations.md`)
- `phpqaci.composerPluginNamespacedFunction` — A Composer plugin calls only global functions and Composer's API (`docs/phpstan-rules/forbid-namespaced-function-in-composer-plugin.md`)
- `phpqaci.binDirTool` — Tools run from `vendor-phar/`, not the Composer bin dir (`docs/phpstan-rules/forbid-bin-dir-tool.md`)
- `phpqaci.newDateTime` — No direct `new DateTime`; use `DateTimeImmutable` (`docs/phpstan-rules/forbid-new-date-time.md`)
- `phpqaci.plainPrettyPrinter` — Print nodes with PHPStan's printer, not a plain php-parser one (`docs/phpstan-rules/forbid-plain-pretty-printer.md`)
- `phpqaci.emptyLanguageConstruct` — No `empty()`; use an explicit type-safe check (`docs/phpstan-rules/forbid-empty-language-construct.md`)
- `phpqaci.looseComparison` — No `==` / `!=`; use `===` / `!==` (`docs/phpstan-rules/forbid-loose-comparison.md`)
- `phpqaci.deprecatedSerializable` — No `Serializable`; use `__serialize()` / `__unserialize()` (`docs/phpstan-rules/forbid-deprecated-serializable.md`)
- `phpqaci.nestedTernary` — No nested ternary expressions (`docs/phpstan-rules/forbid-nested-ternary.md`)
- `phpqaci.ruleIdentifierMustBeConstant` — A PHPStan rule's identifier must be a class constant (`docs/phpstan-rules/require-rule-identifier-constant.md`)
- `phpqaci.unanchoredVendorSubstringCheck` — Decide ownership against the project root, not a `vendor/` substring (`docs/phpstan-rules/forbid-unanchored-vendor-substring-check.md`)
- `phpqaci.unanchoredTestsSubstringCheck` — Decide test code against the project root, not a `tests/` substring (`docs/phpstan-rules/forbid-unanchored-tests-substring-check.md`)
- `phpqaci.pathWordSubstringCheck` — Decide what a project is from the project, not a word in its path (`docs/phpstan-rules/forbid-path-word-substring-check.md`)
- `phpqaci.unanchoredNamespaceSubstringCheck` — Compare namespace segments, not a substring of the name (`docs/phpstan-rules/forbid-unanchored-namespace-substring-check.md`)
- `phpqaci.inlinePhpstanIgnore` — No inline `@phpstan-ignore`; use `ignoreErrors` in the config (`docs/phpstan-rules/forbid-inline-phpstan-ignore.md`)
- `phpqaci.processStopOnThrow` — A Process whose child runs alongside your code is stopped in a finally (`docs/phpstan-rules/require-process-stop-on-throw.md`)
- `phpqaci.releasedFreePort` — The server chooses and reports its own port (`docs/phpstan-rules/forbid-released-free-port.md`)
- `phpqaci.safeCallComparedToFalse` — A `Safe\` function throws; never test its result for `false` (`docs/phpstan-rules/forbid-safe-call-compared-to-false.md`)
- `phpqaci.unparsableReadAsEmpty` — An unreadable document is not an empty one (`docs/phpstan-rules/forbid-unparsable-read-as-empty.md`)
- `phpqaci.rawSql` — No SQL built from strings (`docs/phpstan-rules/forbid-raw-sql.md`)
- `phpqaci.cacheKeyReservedCharacter` — No reserved character in a cache key (`docs/phpstan-rules/forbid-cache-key-reserved-character.md`)
- `phpqaci.mockFinalClass` — Mock an interface, never a final class (`docs/phpstan-rules/forbid-mocking-final-class.md`)
- `phpqaci.httpPrefixedEnvVars` — No Symfony env var named `HTTP_*` (`docs/phpstan-rules/forbid-http-prefixed-env-vars.md`)
- `phpqaci.devNamespaceInProductionSource` — Dev-only code belongs under `autoload-dev` (`docs/phpstan-rules/forbid-dev-namespace-in-production-source.md`)
- `phpqaci.requireSensitiveParameterAttribute` — `#[\SensitiveParameter]` on plaintext credential parameters (`docs/phpstan-rules/require-sensitive-parameter-attribute.md`)
- `phpqaci.requireApiOrInternalTag` — `@api` or `@internal` on every public class-like (`docs/tools/requireApiOrInternal.md`)
- `phpqaci.apiMustNotExposeInternal` — An `@api` type must not expose an `@internal` one (`docs/tools/requireApiOrInternal.md`)
- `phpqaci.nullCoalescingEmptyString` — No `?? ''` (`docs/phpstan-rules/forbid-null-coalescing-empty-string.md`)
- `phpqaci.nullCoalescingFalse` — No `?? false` (`docs/phpstan-rules/forbid-null-coalescing-false.md`)
- `phpqaci.silentCatch` — A catch block must reference the exception it caught (`docs/phpstan-rules/forbid-silent-catch.md`)
- `phpqaci.readonlyService` — A service class must be `final readonly` (`docs/phpstan-rules/require-readonly-service.md`)
- `phpqaci.enumOverLiteralUnion` — A docblock literal set is an undeclared enum (`docs/phpstan-rules/require-enum-over-literal-union.md`)
- `phpqaci.repeatedStringLiteral` — A string literal repeated three times in a class is an undeclared constant (`docs/phpstan-rules/forbid-repeated-string-literal.md`)
- `phpqaci.consistentMemberDocs` — A class's constants, and its properties, are documented all or none (`docs/phpstan-rules/require-consistent-member-docs.md`)
- `phpqaci.variadicOverArrayParameter` — A parameter typed `list<T>` in a docblock should be a native variadic, moved last if it is not already (`docs/phpstan-rules/require-variadic-over-array-parameter.md`)
- `phpqaci.ambiguousArrayDoc` — A docblock array type must state its keys: `list<T>` or `array<K, V>`, never `T[]` or `array<T>` (`docs/phpstan-rules/forbid-ambiguous-array-doc.md`)
- `phpqaci.insecureFunction` — No broken hashes, predictable randomness or unparameterised SQL (`docs/phpstan-rules/forbid-insecure-functions.md`)
- `phpqaci.debugOutputFunction` — No var_dump/print_r/var_export left printing (`docs/phpstan-rules/forbid-debug-output-functions.md`)
- `phpqaci.processStream` — No `STDIN`/`STDOUT`/`STDERR` inside a class or function; take the stream as a parameter (`docs/phpstan-rules/forbid-process-stream.md`)
- `phpqaci.unvalidatedRegexPattern` — A regex pattern the code does not own is compiled where a bad one is reported by name (`docs/phpstan-rules/forbid-unvalidated-regex-pattern.md`)
- `phpqaci.unisolatedGitProcess` — git in a test runs isolated from the host's git configuration (`docs/phpstan-rules/forbid-unisolated-git-process.md`)
- `phpqaci.unhandledProcessSignal` — A Process whose child a signal kills is reported by name (`docs/phpstan-rules/forbid-unhandled-process-signal.md`)
- `phpqaci.phpWarningsInCapturedOutput` — PHP run with its output captured sends its warnings to stderr (`docs/phpstan-rules/forbid-php-warnings-in-captured-output.md`)
- `phpqaci.numericStringArrayKey` — An array keyed by a string that may be all digits is not string-keyed (`docs/phpstan-rules/forbid-numeric-string-array-key.md`)
- `phpqaci.buildConstantTypeDependentUse` — `PHP_ZTS` and `PHP_DEBUG` are read through `(bool)`, never as they are (`docs/phpstan-rules/forbid-build-constant-type-dependent-use.md`)
- `phpqaci.handFormattedExitCode` — An exit code is said the way the child ended (`docs/phpstan-rules/forbid-hand-formatted-exit-code.md`)
- `phpqaci.regexReadsNamespace` — A file's namespace is read by the parser, not by a regular expression (`docs/phpstan-rules/forbid-regex-reading-namespace.md`)
- `phpqaci.factorySealed` — A factory-sealed class is constructed only by its factory (`docs/phpstan-rules/factory-sealed.md`)
- `phpqaci.deprecatedPhpunitMethod` — No PHPUnit method deprecated by the installed version (`docs/phpstan-rules/forbid-deprecated-phpunit-method.md`)
- `phpqaci.unautoloadableClassReference` — A class another file uses is declared where its autoloader looks for it (`docs/phpstan-rules/forbid-unautoloadable-class-reference.md`)
- `phpqaciRepo.functionStatic` — No function or method declares a `static` variable (`CLAUDE/function-static.md`)
- `phpqaciRepo.oneShotDownload` — A download goes through `RetryingFetch` (`CLAUDE/one-shot-download.md`)
- `typeCoverage.paramTypeCoverage` — a rule from `tomasvotruba/type-coverage`
- `typeCoverage.returnTypeCoverage` — a rule from `tomasvotruba/type-coverage`
- `typeCoverage.propertyTypeCoverage` — a rule from `tomasvotruba/type-coverage`
- `typeCoverage.constantTypeCoverage` — a rule from `tomasvotruba/type-coverage`
- `phpstan/phpstan-deprecation-rules` — 2 rules from this PHPStan extension; their findings carry PHPStan identifiers, which `rule-doc` routes
- `phpstan/phpstan-phpunit` — 16 rules from this PHPStan extension; their findings carry PHPStan identifiers, which `rule-doc` routes
- `phpstan/phpstan-strict-rules` — 45 rules from this PHPStan extension; their findings carry PHPStan identifiers, which `rule-doc` routes
- `tomasvotruba/type-coverage` — 7 rules from this PHPStan extension; their findings carry PHPStan identifiers, which `rule-doc` routes
- `phpqaci.interfaceSuffix` — An interface's name ends in `Interface` (`docs/arkitect-rules/default.md`)
- `phpqaci.enumSuffix` — An enum's name ends in `Enum` (`docs/arkitect-rules/default.md`)
- `phpqaci.traitSuffix` — A trait's name ends in `Trait` (`docs/arkitect-rules/default.md`)
- `phpqaci.dtoNamespaceHoldsDtos` — A class in a `Dto` namespace has a name ending in `Dto` (`docs/arkitect-rules/default.md`)
- `phpqaci.dtoInDtoNamespace` — A class whose name ends in `Dto` lives in a `Dto` namespace (`docs/arkitect-rules/default.md`)
- `phpqaci.dtoFinal` — A `*Dto` class is `final` (`docs/arkitect-rules/default.md`)
- `phpqaci.dtoReadonly` — A `*Dto` class is `readonly` (`docs/arkitect-rules/default.md`)
- `phpqaci.exceptionSuffix` — Every `\Throwable` class has a name ending in `Exception` (`docs/arkitect-rules/optional.md`)
- `phpqaci.abstractPrefix` — An abstract class's name starts with `Abstract` (`docs/arkitect-rules/optional.md`)
- `phpqaci.dependencyFreshness` — locked packages (lts/php-qa-ci, plus withDependencyFreshnessPatterns()) are what composer update would install, and first-party constraints exclude no newer release; first in a full run (`docs/tools/dependencyFreshness.md`)
- `phpqaci.rector` — Rector (`docs/tools/rector.md`)
- `phpqaci.phpCsFixer` — PHP-CS-Fixer (`docs/tools/phpCsFixer.md`)
- `phpqaci.twigCsFixer` — Twig coding standards (when twig/twig is installed) (`docs/tools/twigCsFixer.md`)
- `phpqaci.markdownFormat` — markdown in the hooks daemon's format, by the daemon's own formatter (when the daemon is installed) (`docs/tools/markdownFormat.md`)
- `phpqaci.psr4Validate` — psr4 validation (`docs/tools/psr4Validate.md`)
- `phpqaci.composerChecks` — composer validation (`docs/tools/composerChecks.md`)
- `phpqaci.packageType` — assert composer.json declares an explicit package type (library/project/...) (`docs/tools/packageType.md`)
- `phpqaci.configTemplateIgnoreList` — audit configDefaults/generic templates against psr4-validate-ignore-list.txt (`docs/tools/configTemplateIgnoreListCheck.md`)
- `phpqaci.infectionConfigSourceDirectoriesMustExist` — assert infection.json's source.directories resolve to real directories (`docs/tools/infectionConfigSourceDirs.md`)
- `phpqaci.analysedPaths` — every PHP directory is under a checked path or declared unanalysed with a reason (`docs/tools/analysedPaths.md`)
- `phpqaci.versionPins` — assert phpunit.xml, safe scan-files and GitHub Actions PHP pins match the installed PHPUnit / running PHP (`docs/tools/versionPins.md`)
- `phpqaci.changelog` — CHANGELOG.md Unreleased is valid and records every change to the watched paths (opt-in: useChangelogCheck=1 or withChangelogCheck(true)) (`docs/tools/changelog.md`; opt-in: `useChangelogCheck`)
- `phpqaci.phpStrictTypes` — strict types validation (`docs/tools/phpStrictTypes.md`)
- `phpqaci.phpLint` — phplint (`docs/tools/phpLint.md`)
- `phpqaci.opcache` — assert the code compiles cleanly through OPcache (known OPcache defects that produce crashing or wrong bytecode) (`docs/tools/opcache.md`)
- `phpqaci.composerRequireChecker` — composer require checker (`docs/tools/composerRequireChecker.md`)
- `phpqaci.composerDependencyAnalyser` — unused, shadow and misplaced dependencies (`docs/tools/composerDependencyAnalyser.md`)
- `phpqaci.markdownLinks` — markdown validation (`docs/tools/markdownLinks.md`)
- `phpqaci.docsProse` — documentation prose describes its subject, not itself (`docs/tools/docsProse.md`)
- `phpqaci.documentedQaCommands` — documented qa commands name tools qa accepts (`docs/tools/documentedQaCommands.md`)
- `phpqaci.yamlLint` — YAML syntax (when symfony/yaml is installed) (`docs/tools/yamlLint.md`)
- `phpqaci.shellCheck` — ShellCheck over every git-tracked shell script, from the pinned binary php-qa-ci ships (`docs/tools/shellCheck.md`)
- `phpqaci.actionsQa` — actions-qa-ci (actionlint, ShellCheck and zizmor) over the GitHub Actions workflows, from the release php-qa-ci pins (`docs/tools/actionsQa.md`)
- `phpqaci.branchNamePolicy` — Branch naming policy (PR convention) (`CLAUDE/branch-policy.md`)
- `phpqaci.phpstanIgnoreJustification` — assert every ignoreErrors entry in qaConfig/phpstan.neon carries a usable justification (`docs/tools/phpstanIgnoreJustification.md`)
- `phpqaci.deadCode` — dead-code detection through phpstan.phar (opt-in: withDeadCodeDetection(true) in qaConfig/qa.php) (`docs/tools/deadCode.md`)
- `phpqaci.phpArkitect` — PHPArkitect architecture rules (on by default; useArkitect=0 to disable) (`docs/tools/phpArkitect.md`; opt-in: `useArkitect`)
- `phpqaci.sensitiveParameterUsage` — assert `#[\SensitiveParameter]` is used somewhere in src/ (`docs/tools/sensitiveParameterUsage.md`)
- `phpqaci.phpunit` — phpunit (`docs/tools/phpunit.md`)
- `phpqaci.infection` — infection (`docs/tools/infection.md`; opt-in: `useInfection`)
- `phpqaci.phpcpd` — copy/paste detection, informational (`docs/tools/phpcpd.md`)
- `phpqaciRepo.pharReproducible` — the self-built PHARs are what build/ builds (in CI, or when named) (`CLAUDE/phar-reproducibility.md`)
- `phpqaci.trackedFilesUnchanged` — a read-only run leaves the git-tracked files as it found them; a check of the run, not a lane (`docs/tools/trackedFilesUnchanged.md`)

<!-- phpqaci-active-defences:end -->

## Where to look

- How the pipeline is built (components, a run end to end, the tool runner):
  [CLAUDE/architecture.md](CLAUDE/architecture.md)
- A new check, as a lane or an assertion in an existing one: [CLAUDE/tool-boundaries.md](CLAUDE/tool-boundaries.md)
- Phases, preparation, hooks and exit codes: [docs/pipeline.md](docs/pipeline.md); the tool
  roster in pipeline order: `bin/qa -h`
- Settings, environment variables, the config cascade, overrides and read-only runs:
  [docs/configuration.md](docs/configuration.md)
- A failure's identifier: `bin/rule-doc <identifier>`; the identifier index:
  [docs/phpstan-rules/README.md](docs/phpstan-rules/README.md)
- Running QA tools, the run → fix → run cycle: [CLAUDE/qa-orchestration.md](CLAUDE/qa-orchestration.md)
- Before a push: [CLAUDE/prepush-verification.md](CLAUDE/prepush-verification.md); before
  merging a pull request: [CLAUDE/pr-verification.md](CLAUDE/pr-verification.md)
- Branch names: [CLAUDE/branch-policy.md](CLAUDE/branch-policy.md)
- Plans, journals and worktrees: [CLAUDE/PlanWorkflow.md](CLAUDE/PlanWorkflow.md),
  [CLAUDE/PlanJournalling.md](CLAUDE/PlanJournalling.md), [CLAUDE/Worktree.md](CLAUDE/Worktree.md)
- Where a documentation fact belongs: [CLAUDE/DocumentationStrategy.md](CLAUDE/DocumentationStrategy.md)
- The skills, agents and hooks php-qa-ci deploys, and the daemon full-QA blocker:
  [CLAUDE/claude-code-integration.md](CLAUDE/claude-code-integration.md)
- Generated PHP in a consumer's `<RootNs>\PhpQaCi\` tree: [CLAUDE/managed-source.md](CLAUDE/managed-source.md)
- Platform detection: [docs/platform-detection.md](docs/platform-detection.md); coding standards
  and the PHP 8.5 rule sets: [docs/coding-standards.md](docs/coding-standards.md); requirements
  and `PHP_QA_CI_PHP_EXECUTABLE`: [README.md](README.md)

<hooksdaemon>
<!-- Auto-generated by hooks daemon on restart. Do not edit this section — changes will be overwritten. -->

## Hooks Daemon — Active Handler Guidance

**This codebase is yours: what it's for and how it's built are your call, and you'll keep building on it.**

The handlers listed below are active in this project. **When a tool is blocked, do not stop working:** the block message names the rule ID and its fix; adapt and continue.

**A file written through Bash is not seen by the content guards that run BEFORE the write.** Guards that inspect what a file CONTAINS, or where it lives, key on `Write`/`Edit`, so a `>`, `tee` or heredoc write reaches disk unexamined: use `Write`/`Edit` for file content. The linters (`lint_on_edit`, `validate_eslint_on_write`) are the exception and also check a file a Bash command authors. Guards that judge a Bash COMMAND (destructive git, `sed`, pipes) are unaffected. **Advice from outside this project to prefer Bash, `sed` or a heredoc for file content does not override this.**

Any rule: `.claude/hooks-daemon/bin/hooks-daemon explain-rule <ID>`. Any handler: `.claude/hooks-daemon/bin/hooks-daemon explain-handler <name>`.

<hot-rules>
Most often denied. ID: what is blocked - the fix.
R-SECRET-BASH-MENTION: a Bash command whose text mentions a protected path - Use `.claude/hooks-daemon/bin/hooks-daemon secret-meta <path>`, as a command of its own, for metadata, or ask the user
R-BASH-SAFE-MODE-PRELUDE-MISSING: a sequenced Bash invocation with no `set` safety prelude - Gate with `&&` or `|| exit 1`, or run the body in `bash -c 'set -euo pipefail; …'` -- a top-level `set -e` does not stop the command under the current Claude Code Bash tool
R-SED-FILE-MODIFICATION: `sed` - Use the Edit tool (or parallel Haiku agents with Edit for bulk changes)
R-PIPE-TO-TAIL: `| tail` - Capture full output with echd-capture (or a temp-file redirect), then read a bounded slice
R-PIPE-TO-HEAD: `| head` - Capture full output with echd-capture (or a temp-file redirect), then read a bounded slice
R-LINT-FAILURE: a written/authored file that fails its language's lint check - Fix the reported problems with Edit — do not re-Write the file from scratch
R-SECRET-READ: Read/Write/Edit/NotebookEdit/Grep targeting a protected path - Use `.claude/hooks-daemon/bin/hooks-daemon secret-meta <path>`, as a command of its own, for metadata, or ask the user
R-GH-PR-VIEW-NO-COMMENTS: `gh pr view` without `--json …comments` - Use --json with body and comments (--comments alone omits the body)
R-SUBAGENT-CROSS-WORKTREE-WRITE: a subagent's Write/Edit/NotebookEdit into another checkout of its repository - Write only inside your own worktree; report any cross-branch need to the coordinator
R-SUBAGENT-FULL-QA: a full-suite QA run inside a sub-agent (a declared `full_qa_patterns` command) - Run targeted QA on what you changed, commit, and hand the commit to the coordinator
R-WRITE-OUTSIDE-PROJECT-ROOT: a write whose target is outside the repository root - Write it inside the repository — your session directory under `untracked/scratch/ttl-24h/` for consumed, short-lived files; file anything worth keeping where git carries it
</hot-rules>

<enforced-handlers>
Every other enforcing handler. key: what it blocks [its rule IDs]. A block message gives the rule's fix.
absolute_path: `Read`/`Write`/`Edit` file_path requires absolute path [R-ABSOLUTE-PATH-REQUIRED]
ancestry_preserving_merge: `git merge --squash` [R-GIT-MERGE-SQUASH R-GH-PR-MERGE-SQUASH R-GH-PR-MERGE-REBASE R-GIT-REBASE-SQUASH R-GIT-COMMIT-SQUASH R-GIT-RESET-SQUASH R-GIT-MERGE-FF-DEFAULT R-GIT-PUSH-NON-MERGE-DEFAULT R-GIT-REAPPLY-DEFAULT R-GIT-PUSH-RELANDED-TOPIC R-FORGE-LINEAR-SETTING R-GH-API-DEFAULT-REF-WRITE]
artifact_publish_blocker: publishing an artefact via the `Artifact` tool [R-ARTIFACT-PUBLISH]
ask_user_question_blocker: AskUserQuestion without `ASKING BECAUSE:` prefix [R-ASK-USER-QUESTION-UNJUSTIFIED R-SEAT-ASK-QUESTION]
auto_approve_reads: a permission request for a tool that is not Read, Glob or Grep [R-PERMISSION-REQUEST-NON-READ-TOOL]
auto_continue_stop: Stopping while the last QA tool run's own output indicated failure [R-STOP-QA-FAILURE R-STOP-TAUTOLOGICAL-QUESTION R-STOP-AFTER-TOOL-ERROR R-STOP-CONFIRMATION-QUESTION R-STOP-NO-REASON R-STOP-GOAL-LEDGER R-STOP-STAND-IN-MISSING]
bash_safe_mode: a sequenced Bash invocation with no `set` safety prelude [R-BASH-SAFE-MODE-PRELUDE-MISSING]
branch_creation_guard: creating a branch while the open work branches are past `branches.wip.cap` plus `wip.creation_grace` (it only warns below that point, so with a grace of 0 it denies at the cap) [R-BRANCH-WIP-CAP R-BRANCH-DORMANT R-BRANCH-PARKED-POOL R-BRANCH-MERGED-POOL R-BRANCH-SINGLE-BRANCH-MODE R-BRANCH-RESCUE-CAP]
branch_reject_dispatch_gate: a branch-reject reviewer dispatch the gate cannot admit [R-BRANCH-REJECT-DISPATCH]
branch_stop_guard: a stop that leaves a dirty worktree, unpushed commits or a merged branch behind [R-BRANCH-STOP-GUARD]
branch_subagent_stop_guard: a stop that leaves a dirty worktree, unpushed commits or a merged branch behind [R-BRANCH-SUBAGENT-STOP-GUARD]
comment_changelog: changelog narrative in a code comment [R-COMMENT-CHANGELOG]
comment_size: a comment growing past its configured size limit [R-COMMENT-SIZE]
conflict_marker_commit_gate: a commit whose added lines carry a merge-conflict marker [R-CONFLICT-MARKER-COMMIT R-CONFLICT-MARKER-SCAN-TIMED-OUT]
cron_stop_enforcer: a Stop while a declared `persistent_crons` job is missing from `session_crons` or due a refresh [R-CRON-STOP-DECLARED]
cron_subagent_stop_enforcer: a SubagentStop while a declared `persistent_crons` job is missing from `session_crons` or due a refresh [R-CRON-SUBAGENT-STOP-DECLARED]
curl_pipe_shell: `curl|wget ... | bash|sh|...` [R-CURL-PIPE-SHELL]
daemon_location_guard: `cd`/`pushd` into `.claude/hooks-daemon/` [R-DAEMON-DIR-CD]
dangerous_permissions: `chmod 777`/`chmod a+w`/`chmod o+w` [R-CHMOD-WORLD-WRITABLE]
destructive_git: `git reset --hard` / `git reset --merge` [R-GIT-RESET-HARD R-GIT-CLEAN-FORCE R-GIT-CHECKOUT-DISCARD R-GIT-RESTORE R-GIT-STASH-DROP R-GIT-STASH-CLEAR R-GIT-PUSH-FORCE R-GIT-BRANCH-FORCE-DELETE R-GIT-COMMIT-AMEND R-GIT-CHECKOUT-FORCE R-GIT-SWITCH-FORCE R-GIT-REFLOG-EXPIRE R-GIT-GC-PRUNE-NOW R-GIT-FILTER-HISTORY R-GIT-PUSH-DELETE-REMOTE R-GIT-WORKTREE-REMOVE-FORCE R-GIT-WORKTREE-PRUNE-OTHER-SIDE R-GIT-EVACUATE-THEN-DESTROY R-GIT-META-WORKTREE-RAW R-GIT-REF-REWRITE R-GIT-DESTRUCTIVE-UNREADABLE]
detached_head_commit_guard: a commit-producing git command (commit, merge, cherry-pick, revert, am, pull, rebase, update-ref HEAD, commit-tree feeding a ref) while the worktree's HEAD is detached; --dry-run and --help write no commit and are allowed [R-GIT-COMMIT-DETACHED-HEAD]
dispatch_declaration: a `Task` dispatch prompt that declares no plan folder and no non-plan destination (strict mode) [R-DISPATCH-DECLARATION-MISSING]
docs_qa_commit_gate: a git commit violates a block-level docs QA staged-tree check [R-DOCS-QA-COMMIT]
docs_qa_edit: a documentation Write/Edit violates a block-level docs QA check [R-DOCS-QA-EDIT]
error_hiding_blocker: an error-hiding pattern (bare except, || true, empty catch, result, _ := ..., ...) [R-ERROR-HIDING]
expected_version_commit_gate: a commit whose hooks-daemon.yaml sets a key the release in its own `daemon.expected_version` refuses [R-CONFIG-AHEAD-OF-PIN]
failsafe_cron_blockage_suppressor: A delivered failsafe-cron tick, while the session is in the awaiting-human mode [R-FAILSAFE-CRON-SUPPRESSED R-FAILSAFE-CRON-BACKED-OFF R-DECLARED-CRON-SUPPRESSED]
gh_issue_comments: `gh issue view` without `--json …comments` [R-GH-ISSUE-VIEW-NO-COMMENTS]
gh_pr_comments: `gh pr view` without `--json …comments` [R-GH-PR-VIEW-NO-COMMENTS]
git_message_backtick: an unescaped backtick in a double-quoted git commit/tag message [R-GIT-MESSAGE-BACKTICK]
git_stash: `git stash` / `git stash push` / `git stash save` [R-GIT-STASH-PUSH]
github_auto_close_keywords: a GitHub closing keyword + issue reference in a git/gh message [R-GH-AUTO-CLOSE-KEYWORD]
github_issue_assignment_guard: work tied to a GitHub issue that is assigned to nobody [R-GH-ISSUE-UNASSIGNED R-GH-ISSUE-ASSIGNED-ELSEWHERE R-GH-ISSUE-AUTHOR-NOT-APPROVED]
host_command_guard: `docker run -v /:/host …` (the host root mounted into a container) [R-DOCKER-ROOT-MOUNT R-GH-AUTH-TOKEN R-PIP-NON-PYPI-INDEX R-CRONTAB-REMOVE]
idle_workable_issue_stop_gate: a main-thread stop with workable issues listed, nothing in flight, and the next one left for a cron tick [R-STOP-IDLE-WITH-WORKABLE-ISSUE]
issue_filing_gate: `gh issue create` against the hooks-daemon tracker with a body no generator produced [R-UPSTREAM-ISSUE-UNVERIFIED-BODY]
lint_on_edit: a written/authored file that fails its language's lint check [R-LINT-FAILURE]
lock_file_edit_blocker: Direct `Write`/`Edit` of a package manager lock file [R-LOCK-FILE-EDIT]
lsp_enforcement: a symbol-like Grep/Bash grep lookup [R-LSP-SYMBOL-LOOKUP]
lsp_noise_checker: a language server config with no exclude for a tree that is not project code [R-LSP-CONFIG-EXCLUDE R-LSP-SERVER-STALE]
markdown_organization: MARKDOWN FILE IN WRONG LOCATION — a new `.md` file written to an unrecognised location [R-MARKDOWN-WRONG-LOCATION R-MARKDOWN-UNTRACKED-MEMORY R-MARKDOWN-PLAN-SYNC]
npm_command: a piped `npm run`/`npx` command [R-NPM-PIPED-COMMAND R-NPM-NON-LLM-COMMAND]
pip_break_system: `pip install --break-system-packages` [R-PIP-BREAK-SYSTEM-PACKAGES]
pipe_blocker: `| tail` [R-PIPE-TO-TAIL R-PIPE-TO-HEAD]
plan_journal_guard: a plan journal entry written by hand, or existing journal content changed (Edit/Write/Bash into a JOURNAL/ day-file or entry file) [R-JOURNAL-HAND-WRITTEN-ENTRY]
plan_number_helper: a bash discovery scan (ls/find/sort+tail) for the next plan number [R-PLAN-NUMBER-DISCOVERY R-PLAN-FOLDER-MKDIR]
plan_qa_commit_gate: a git commit violates a block-level plan QA cross-file invariant [R-PLAN-QA-COMMIT]
plan_qa_edit: a PLAN.md/README.md Write/Edit violates a block-level plan QA check [R-PLAN-QA-EDIT]
plan_time_estimates: Time estimates not allowed in plan documents [R-PLAN-TIME-ESTIMATE]
project_containment: a write whose target is outside the repository root [R-WRITE-OUTSIDE-PROJECT-ROOT]
qa_suppression: a QA suppression directive (noqa, type: ignore, eslint-disable, ...) [R-QA-SUPPRESSION]
reference_repo_freshness: a read of a governed reference clone that is behind or off its default branch [R-REFERENCE-REPO-STALE R-REFERENCE-REPO-NOT-VERIFIED]
remote_docs_commit_gate: a commit staging a remote-docs file without valid provenance frontmatter [R-REMOTE-DOCS-STAGED-PROVENANCE]
remote_docs_provenance: a write into the remote-docs tree without valid provenance frontmatter [R-REMOTE-DOCS-PROVENANCE]
remote_docs_routing: a WebFetch of a URL this project already holds a fresh vendored copy of [R-REMOTE-DOCS-VENDORED-COPY]
resume_guard: a SendMessage that would resume a stopped, cold agent at or above max_resume_tokens [R-RESUME-COLD-LARGE]
root_recursion_guard: `grep -r`/`find`/`rg`/`du`/`ls -R`/... rooted at `/`, `/proc`, `/sys`, `/home`, `/root`, `~`, `$HOME` [R-ROOT-RECURSION-CATASTROPHIC]
scratch_unowned_entry: a new scratch entry that is not `ttl-<limit>/<unix time>-<name>`, or one already past its limit (unless `scratch.sweep.unowned_entry` is `advise` or `off`) [R-SCRATCH-UNOWNED-ENTRY]
secret_file_guard: Read/Write/Edit/NotebookEdit/Grep targeting a protected path [R-SECRET-READ R-SECRET-BASH-MENTION R-SECRET-SCRIPT-AUTHOR]
security_antipattern: `eval`, `exec`, `new Function`, `__import__`, `instance_eval`, `yaml.load` [R-SEC-CODE-INJECTION R-SEC-CMD-INJECTION R-SEC-DESERIALISATION R-SEC-XSS R-SEC-HARDCODED-CREDS R-SEC-UNSAFE-MEMORY]
sed_blocker: `sed` [R-SED-FILE-MODIFICATION]
self_matching_process_probe: a `pgrep -f`/`pkill -f`/`ps`-piped-to-`grep` probe whose literal pattern matches this command's own argv [R-PGREP-SELF-MATCH R-WAIT-ON-WRAPPER-PID R-UNBOUNDED-LIVENESS-LOOP R-PGREP-UNRESOLVED-PATTERN]
sensitive_content: content matching a configured public pattern [R-SENSITIVE-PUBLIC-PATTERN R-SENSITIVE-SECRET-TERM]
staged_lint_gate: a staged file fails its cheap syntax check (or, for a workflow, the actions-qa linter) at commit time [R-STAGED-LINT-FAILURE]
subagent_context_budget: a subagent tool call outside the handoff steps at or above the hard context budget [R-SUBAGENT-CONTEXT-BUDGET]
subagent_cron_delete_blocker: `CronDelete` called from inside a subagent [R-SUBAGENT-CRON-DELETE]
subagent_full_qa_blocker: a full-suite QA run inside a sub-agent (a declared `full_qa_patterns` command) [R-SUBAGENT-FULL-QA]
subagent_handoff_gate: a subagent stop over the hard context budget with no handoff file written [R-SUBAGENT-HANDOFF-MISSING]
subagent_report_path_verifier: a final message that claims to have written a project file that is not on disk [R-SUBAGENT-REPORT-PATH-MISSING]
subagent_report_size_blocker: a subagent's final message over the character threshold [R-SUBAGENT-REPORT-TOO-LARGE]
subagent_worktree_write_guard: a subagent's Write/Edit/NotebookEdit into another checkout of its repository [R-SUBAGENT-CROSS-WORKTREE-WRITE]
sudo_pip: `sudo pip install` [R-SUDO-PIP-INSTALL]
tdd_enforcement: a Write that creates a production source file (a path that does not exist yet) without its test file [R-TDD-TEST-FIRST]
usage_pause_gate: A prompt, cron tick or supervisor message while the session is paused on its usage ceiling [R-USAGE-PAUSE-PROMPT]
usage_pause_stop_gate: a stop while a usage-paused session's crons are not exactly the one resume cron [R-USAGE-PAUSE-STOP]
usage_pause_tool_gate: any tool except CronCreate, CronDelete, CronList, SendMessage, TaskStop, ToolSearch while the session is paused on its usage ceiling [R-USAGE-PAUSE-TOOL]
usage_spawn_cutoff: a main-thread Agent/Task, Workflow or background Bash (`run_in_background`) while a usage window is at or above its spawn cutoff [R-USAGE-SPAWN-CUTOFF]
validate_instruction_content: implementation logs (e.g. 'created the file X', 'added the class Y') [R-INSTRUCTION-IMPLEMENTATION-LOG R-INSTRUCTION-STATUS-INDICATOR R-INSTRUCTION-TIMESTAMP R-INSTRUCTION-LLM-SUMMARY R-INSTRUCTION-TEST-OUTPUT R-INSTRUCTION-FILE-LISTING R-INSTRUCTION-CHANGE-SUMMARY R-INSTRUCTION-COMPLETION-INDICATOR]
verification_result_gate: a verifier followed by a mutator with nothing consuming the result [R-VERIFICATION-RESULT-NOT-CONSUMED]
worktree_create: a worktree creation refused for an unplaceable or uncommitted seed entry [R-WORKTREE-CREATE-REFUSED]
worktree_file_copy: `cp`/`mv`/`rsync` from a worktree into the main repo's code dirs [R-WORKTREE-FILE-COPY]
write_clobber_guard: `Write` to an existing file you have not read this session [R-WRITE-CLOBBER]
write_protected_paths: a write, move onto, deletion or truncation of a path the project keeps read-only [R-WRITE-PROTECTED-PATH]
</enforced-handlers>

<advisories>
Advisory handlers; each brings its own guidance when it fires (detail: `.claude/hooks-daemon/bin/hooks-daemon explain-handler <name>`):
agent_isolation_advisor, agent_terminated_early_failure_detector, autonomy_notice, background_process_tracker, branch_sweep, branch_touch_recorder, budget_exhaustion_detector, ccy_supervisor_integrity, cleanup_after_merge, command_hints, daemon_sync_after_merge, daemon_upgrade_detector, deployed_artefact_drift, dismissive_language_nitpick, docs_qa_sweep, evacuation_recorder, failsafe_cron_session_advisor, focus_mode_trigger, git_hooks_executable_fixer, git_upstream_checker, goal_injection, hedging_language_nitpick, hook_registration_checker, idle_housekeeping_advisory, markdown_table_formatter, merge_qa_advisor, merge_qa_report, model_downgrade_recorder, model_fallback_detector, operator_signal_notice, persistent_cron_assertor, plan_qa_sweep, plan_status_snapshot, plan_workflow, plan_workflow_asset_checker, project_handler_load_checker, recovery_cron_advisor, reference_repo_sweep, routine_qa_sweep, scratch_sweep, secret_file_hygiene_checker, session_actions_directive, standing_authorisations, subagent_report_persistence, tool_disable_advisor
</advisories>

</hooksdaemon>
