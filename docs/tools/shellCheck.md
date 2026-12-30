# ShellCheck

**Identifier**: `phpqaci.shellCheck`

A check that every git-tracked shell script in the project passes ShellCheck at `warning`
severity, using the pinned static binary php-qa-ci ships.

## What it is about

PHP projects carry Bash: CI wrappers, deploy scripts, git hooks, `bin/` stubs. Nothing else in
the pipeline reads a shell script — `phpLint` parses PHP only — so a defect there is found by
whatever the CI runner happens to do, if anything.

That is not a hypothetical. php-qa-ci itself ran ShellCheck as a separate GitHub Actions job, and
an SC2034 in `scripts/build-phar.bash` sat red on the default branch while every local full
pipeline reported exit 0. Every PR was unmergeable and no local run could say why. A green
`bin/qa` has to mean a green branch, which means the check belongs in the pipeline, not beside it.

## The binary is vendored and pinned

Three ShellCheck versions were in play when this lane was written: one pinned in the CI job, one
from the development host's package manager, one upstream. A check whose version depends on where
it runs is not the same check — a finding appears or disappears with the host.

So upstream's official static builds are committed: `linux.x86_64` at `vendor-bin/shellcheck` and
`linux.aarch64` at `vendor-bin/shellcheck.linux.aarch64`, both of the release named in
`vendor-bin/shellcheck.version`, with upstream's GPLv3 text in `vendor-bin/shellcheck.LICENSE.txt`
(the same file in both release assets). Nothing is fetched when the lane runs. The lane compares
the build it runs with the pin on every run and **crashes** on a mismatch rather than reporting a
verdict from an unknown build. It is not a PHAR because it is not PHP: ShellCheck is a compiled
Haskell executable.

### On an aarch64 host

On a Linux host whose CPU reports `aarch64` or `arm64`, the lane runs
`vendor-bin/shellcheck.linux.aarch64`; on `x86_64` or `amd64`, `vendor-bin/shellcheck`. The
version check applies to both builds alike, and a checkout missing either is reported by
`composer install` as broken, with the command that restores it.

Any other host (macOS, Windows, another CPU) crashes with the host named: upstream publishes no
static Linux build for it.

Maintainers refresh both builds through `bin/shellcheck-install update`, which downloads and
unpacks every build before it replaces any, so a failed download leaves the committed builds and
the pin all of one release. `scripts/tool-install.bash` calls it, and `composer update` and the
scheduled `update-deps.yml` workflow run that. An
update is the maintainer path, so it does nothing unless `phive` is installed, as the PHAR
rebuilds need Box. That
updater is PHP rather than Bash — an HTTP release lookup and a `PharData` extract, with the
decision table unit-tested — per the "Bash is for invocation, PHP is for logic" rule in
[CLAUDE/architecture.md](../../CLAUDE/architecture.md#bash-is-for-invocation-php-is-for-logic-owner-ruling-non-negotiable).

## What gets checked

By default, every **git-tracked** file that either

- carries a shell extension (`.bash`, `.sh`), or
- opens with a shell shebang (`sh`, `bash`, `dash`, `ksh`, directly or through `env`).

The shebang route is what finds extensionless wrappers such as `bin/phpstan` without anyone
listing them. Tracking is the contract, so untracked scratch is never checked and a new script is
covered the day it is committed.

A project that wants a different set names it in `qaConfig/qa.php`:

```php
return static fn (QaConfigBuilder $qa): QaConfigBuilder => $qa
    ->withShellCheckGlobs('scripts/*.bash', 'deploy/*');
```

Globs replace discovery entirely — the project has said which files it means. `*` crosses
directory separators, so `scripts/*.bash` covers nested directories too. `withIgnoredPaths()`
still subtracts from whichever set was produced.

A glob list that matches nothing **fails the lane**. Silence from a hand-written list is a broken
configuration, not a clean result.

## Files the Claude Code hooks daemon owns are skipped

A project that uses the Claude Code hooks daemon tracks third-party files: the forwarder scripts
the daemon generates in `.claude/hooks/`, rewritten on every upgrade, and sometimes its install
folder, `.claude/hooks-daemon/`. A finding in one of them (typically SC2034, a variable assigned
but never used) is one the project cannot fix, so the lane does not check them.

Two things mark a file as daemon-owned:

- a header comment line beginning `# DAEMON-OWNED FILE` within the first ten lines, which the
  daemon writes into every file it generates. The marker decides, not the directory, so a
  hand-written script in `.claude/hooks/` is still checked;
- a path under `.claude/hooks-daemon/`, whatever the file says.

The lane prints how many files it skipped and why, for example
`2 file(s) skipped: generated or installed by the Claude Code hooks daemon, which rewrites them on every upgrade`,
so the skip is never silent. The `withShellCheckGlobs()` set and `-p` are subject to the same skip.

## PHP output captured by a command substitution

ShellCheck has no rule for this, so the lane reads the same scripts itself, and the tracked
workflows directly under `.github/workflows/` (`*.yml`, `*.yaml`), which ShellCheck is not handed.
A workflow is read as a whole file, not only its `run:` scripts. It fails on a command substitution, `$(...)` or backticks, that runs PHP without
`-d display_errors=stderr` (or `display_errors` set to `0`, `off`, `no` or `false`):

```text
scripts/build-phar.bash:169: PHP's output is captured with its warnings on stdout
```

The PHP CLI displays errors on stdout unless an ini says otherwise, so a warning or deprecation
becomes part of the captured value: a version, a message, JSON. This is the shell form of
[`phpqaci.phpWarningsInCapturedOutput`](../phpstan-rules/forbid-php-warnings-in-captured-output.md),
whose page carries why and what is not reported.

The program is the first word of the substitution that is not a `NAME=value` assignment. It runs
PHP when its file name is `php` with an optional version, or is a git-tracked script of the
project whose shebang runs PHP (`"$binDir/qa"` in a project that tracks `bin/qa`), or is a variable
named for the PHP binary (`$PHP`, `${PHP_BINARY:-php}`), or a variable whose last assignment in the
same file names one of these. A quoted here-document is literal and not read; `$((...))` is
arithmetic. Composer is not PHP here: it keeps its own warnings off stdout.

The scan reads one line at a time and only a substitution, so it does not report PHP whose output
is captured another way: a bare `php x | jq`, a redirect to a file, a process substitution
(`< <(php x)`), a substitution that begins with `cd d &&`, one that pipes into PHP, one that runs
PHP behind `timeout` or `sudo`, a `$(` that spans lines without a backslash continuation, or a variable assigned from a substitution.
A `display_errors=0` written anywhere in the body counts as the setting, and a substitution in a
trailing comment (`echo ok # $(php x.php)`) is reported.

```bash
# WRONG — a deprecation in the phar becomes the version
version="$(php "$phar" --version | awk 'NR==1')"

# RIGHT
version="$(php -d display_errors=stderr "$phar" --version | awk 'NR==1')"
```

## How it runs

- In the full pipeline, last of the shipped lanes in the linting phase (a Symfony project's
  [Twig Lint](twigLint.md) follows it).
- Standalone: `vendor/bin/qa -t shellCheck` (aliases `-t sc`, `-t shellcheck`).
- `-p <path>` narrows the discovered set to files under that path.
- One invocation: `vendor-bin/shellcheck --severity=warning -- <files...>` from the project root
  (`vendor-bin/shellcheck.linux.aarch64` on an aarch64 host).
- Exit `0` passes, exit `1` is findings and fails, anything else is a **crash** — ShellCheck
  returns `2` when it cannot read a file, and reporting that as a finding would hide a broken
  checkout behind a fixable-looking failure.
- A project in no git repository skips with a reason: there is no tracked file set to check
  against. A repository git will not read (another user's checkout, say) fails with git's answer.

## How to fix a failure

ShellCheck names the file, line and `SCxxxx` code, and every code has a wiki page at
`https://www.shellcheck.net/wiki/SCxxxx`. Fix the script.

Where a finding is genuinely a false positive, a targeted `# shellcheck disable=SCxxxx` directive
**with a justification comment** goes immediately above the line — never a blanket disable at the
top of a file, and never a lowered severity. Note that a variable only read by a `source`d script
looks unused to ShellCheck; exporting it states the contract instead of hiding the warning.

## Implementation

- Lane: [`ShellCheckTool`](../../src/Pipeline/Lane/ShellCheckTool.php).
- Discovery: [`ShellFileFinder`](../../src/Pipeline/Lane/ShellCheck/ShellFileFinder.php).
- Daemon-owned files: [`DaemonOwnedFiles`](../../src/Pipeline/Lane/ShellCheck/DaemonOwnedFiles.php).
- Captured PHP output: [`CapturedPhpOutputScanner`](../../src/Pipeline/Lane/ShellCheck/CapturedPhpOutputScanner.php).
- The pin, the path and the fetch command: [`ShellCheckBinary`](../../src/Pipeline/Config/ShellCheckBinary.php).
