# GitHub Actions Integration

## Quick Start

### Installation

```bash
# Run from your project root
vendor/lts/php-qa-ci/scripts/install-github-actions.bash
```

Or manually:

```bash
mkdir -p .github/workflows
cp vendor/lts/php-qa-ci/templates/github-actions/php-qa-ci.yml .github/workflows/qa.yml
```

### Commit and Push

```bash
git add .github/workflows/qa.yml
git commit -m "Add PHP QA pipeline"
git push
```

The workflow runs on every pull request push, and on a push to the branches listed under `push: branches:` in the file (`main`, `master` and `php8.5`). If your default branch is not one of them,
add it there.

## Features

### One Run per Push

A push to a branch with an open pull request raises two events, `push` and `pull_request`. The
template listens to `pull_request` for every pull request and to `push` only for the default
branch, so each push to a pull request runs the pipeline once, and the merge runs it once more on
the default branch, where the result gates a release. A newer push to a pull request cancels the
run it supersedes; a run on the default branch is never cancelled. Do not list a work branch, or a
long-lived branch with an open pull request, under `push:`: each push to it would run twice.

### Documentation-Only Pushes

The `push` trigger carries a `paths` filter, so a push that changes only Markdown or `docs/` starts
no run. The filter keeps in `CHANGELOG.md`, `CLAUDE.md` and `AGENTS.md` files, `.claude/` and
`.github/`, which change how agents and tools behave. `CHANGELOG.md` has to stay: the release
workflow runs after a green push run, and merging a release pull request changes that file and
nothing else, so a filter that dropped it would leave the release unpublished. A project whose
documentation is part of its build adds those paths back, after the `!` lines. Pull requests are
not filtered: a required check on a pull request that never starts would leave it waiting.

### Read-Only Token

The workflow sets `permissions: contents: read`. The pipeline runs third-party code (every Composer
plugin and script, every test), and none of it needs to write to your repository. The one job that
writes, the opt-in coverage comment, is granted `pull-requests: write` for itself alone.

### Dynamic PHP Version Detection

A step of the `qa` job detects the PHP version from your `composer.json` file's `require.php`
constraint. No manual configuration needed. It selects the first version in the file's list
(`8.5 8.4 8.3 8.2 8.1 8.0`) that appears anywhere in the constraint, so a project on a newer PHP adds
the version to the front of the list.

### Smart Git Operations

- **Full history**: the `qa` job checks out with `fetch-depth: 0`, which the opt-in
  `changelog` lane needs
- **Any bin-dir**: every step runs `"$(composer config bin-dir)/qa"`, so a project that sets
  `config.bin-dir` needs no edit
- **actions-qa-ci**: `composer install` installs the pinned actions-qa-ci bundle the `actionsQa`
  lane needs, through php-qa-ci's Composer plugin, so no separate step is needed; the bundle is
  never committed ([docs/tools/actionsQa.md](tools/actionsQa.md))

### Tool-Specific Runs

Manually trigger specific tools from GitHub UI:

- Actions -> PHP QA Pipeline -> Run workflow -> Select tool

### Artifact Storage

- Test results saved for 7 days
- Coverage reports available for download
- Useful for debugging failed builds

## Configuration

### Environment Variables

Add these to the `env:` section of your workflow:

```yaml
env:
  CI: true                          # Required
  phpUnitCoverage: 0                # Disable coverage
  phpqaQuickTests: 1                # Quick test mode
  useInfection: 0                   # Skip mutation testing
  phpqaMemoryLimit: 4G              # Memory limit for all QA tools
```

### Coverage Driver

The template sets up PHP with `coverage: pcov`, the faster of the two
[coverage drivers](configuration.md#coverage-driver) the pipeline uses. A workflow copied from an
earlier template has `coverage: xdebug` and an `xdebug.mode=coverage` ini line; it keeps working
with Xdebug, and switching it to `coverage: pcov` (dropping the ini line) makes the coverage run
faster. Keep Xdebug if your `phpunit.xml` asks for path or branch coverage, which pcov cannot
collect.

### Fixes

A run on GitHub Actions is read-only: Rector and PHP CS Fixer dry-run and fail on a pending
change. The `php-qa-ci.yml` template commits nothing. To have the fixes applied and committed back
to the pull request, install the [`qa-autofix.yml` template](#inline-barrier-autofix--read-only-gate)
instead.

### Coverage Comment

Set the repository variable `PHP_QA_CI_COVERAGE_REPORT` to `true` (Settings -> Secrets and
variables -> Actions -> Variables) and a pull request from the same repository gets a coverage
summary comment. The job is off otherwise, skipped for a fork's pull request (a fork's token cannot
comment) and never fails the pull request.

### GitHub Repository Settings

#### Required Permissions

None for the `php-qa-ci.yml` template: its token only reads. The
[release workflow](#release-automation) needs "Read and write permissions" and "Allow GitHub
Actions to create and approve pull requests" under Settings -> Actions -> General -> "Workflow
permissions".

#### Branch Protection (Recommended)

1. Go to Settings -> Branches
2. Add rule for your default branch
3. Check "Require status checks to pass before merging"
4. Select the required **check-run** names — the job names, not the workflow name: **QA
   Pipeline** and **QA Pipeline on arm64**. The `qa` job of the `php-qa-ci.yml` template runs on
   x86_64 and on arm64, and its two legs have those names whatever PHP version it detects. ("PHP
   QA Pipeline" is the workflow name shown in the Actions tab, not a selectable status check.)
   `scripts/setup-branch-protection.bash` sets the same checks. The optional "Coverage Report"
   job is not required.

#### arm64 by default, and opting out

Both templates run their QA on two GitHub-hosted runners, `ubuntu-24.04` (x86_64) and
`ubuntu-24.04-arm` (aarch64), each leg a job of its own (`qa` and `qa-arm64`; `gate` and
`gate-arm64`) with a constant check name. Code that is built and tested only on x86_64 reaches
arm64 users (Apple silicon, Graviton and Ampere servers, a Raspberry Pi) untested, and the
`actionsQa` lane reports such a workflow (`actionsqaci.arm64Runner`).

To switch the arm64 leg off without deleting anything, set the repository variable `CI_ARM_LEG`
to `off` (the comparison ignores case, so `OFF` also switches it off); clearing it, or any value
that is not `off`, runs the leg again. A job skipped by its own `if` is reported as a success
under its name, so branch protection keeps requiring `QA Pipeline on arm64` (or
`QA gate (read-only qa) on arm64`) and stays satisfied while the leg is off. In `qa-autofix.yml`
the `gate-status` job treats the skipped leg as passing and posts a success status for the arm64
context (`arm64 leg off (CI_ARM_LEG)`), so an auto-fixed head is not left without it. The
`actionsQa` lane stays clean, because the arm64 job is still there.

The repository variable `CI_RUNNER_LABEL`, when set, is the runner label of the x86_64 leg
(default `ubuntu-24.04`). It is read only for a private repository, and for a run that is not a
pull request from a fork: a fork's pull request, a public repository and an event with no
repository field all get `ubuntu-24.04`, so an organisation-wide variable never moves a public
repository onto a self-hosted label and a self-hosted label never runs a fork's code. The runner
the label names must be ephemeral (one job per runner, fresh each time): the deploy-key step
writes private keys into `~/.ssh`, and each job that does so ends with an `always()` step that
removes them. The gate checkout keeps the token, as it always did (the changelog check of a
default-branch run asks the remote for its default branch, which fails without it), so the
protection of a self-hosted runner is that it is ephemeral and that cleanup.

A self-hosted runner has its PHP and extensions pre-provisioned by its administrator (job users
have no `sudo`, and egress is usually an allowlist). The `qa` and `gate` jobs, whose runner the
label can choose, therefore run `shivammathur/setup-php` only when `runner.environment` is
`github-hosted`; on any other runner the step "Check the pre-provisioned PHP" installs nothing
and fails with a message unless the installed `php` is the major.minor the detect step chose,
every extension in the job's `QA_PHP_EXTENSIONS` (plus `filter`, `hash`, `openssl`, `pcntl`,
`posix`, `tokenizer`) is loaded, and `composer` is version 2. A coverage driver (`pcov` or
`xdebug`) is not required: without one the run goes on without coverage, and `qa` prints a
notice. The runner needs one PHP binary per supported minor version on `PATH`, named
`php8.4` and `php8.5` as the ondrej packages provide: the check selects `php<major.minor>` of
the detected version and puts a `php` link to it first on `PATH`, in a directory under
`RUNNER_TEMP`, so `composer` and `qa` use it. Both steps read the detected version, and a
test keeps the extension list of `setup-php` equal to the job's `QA_PHP_EXTENSIONS`, so they
cannot drift. The check does not set `memory_limit`; the provisioned
`php.ini` must. The `autofix` job and the `qa-arm64` and
`gate-arm64` jobs run on fixed hosted labels and keep `setup-php` as it was; the arm jobs carry
the same pair of steps, which never takes the self-hosted branch.

In the pipeline template `coverage-report` needs only `qa`, so a failure of the `qa-arm64` job
no longer skips the coverage comment.

A repository that has no arm64 runner at all, and so deletes the arm64 job, stops requiring its
check (`scripts/setup-branch-protection.bash --no-arm64`) and records a
whole-repository exception for `actionsqaci.arm64Runner` in `.github/actions-qa-ci.yml`: the
workflow's path with a hazard, a scope and a decision (`actions-qa rule-doc actionsqaci.arm64Runner` shows the shape). Until then the `actionsQa` lane reports the workflow.

## Inline-Barrier (autofix → read-only gate)

Template: `templates/github-actions/qa-autofix.yml`

Jobs daisy-chained with `needs:`. The autofix job writes and commits fixes back on PRs;
the gate job validates the fixed tree read-only in the **same run**; on a pull request the
gate's result is then posted as a commit status on the commit the gate checked out:

```text
autofix (PR only: WRITE fixers + commit back) ──needs──► gate (READ-ONLY qa) ──needs──► gate-status (PR only)
```

1. **autofix** runs only on `pull_request`. It checks out the PR branch **tip**, applies the
   fixers in WRITE mode (`QA_READONLY=0` → Rector + PHP CS Fixer rewrite), and if anything
   changed commits + pushes it back to the PR branch. It is **skipped** on push to the default
   branch (already clean, arriving from an auto-fixed PR).
2. **gate** (`needs: autofix`) checks out the same (possibly auto-fixed) tip and runs the
   pipeline **read-only**. On GitHub Actions php-qa-ci auto-enables read-only
   (`detectReadOnly`), so the fixers run as `--dry-run` and **fail on any pending change**;
   PHPStan etc. run as normal.

### Why no re-trigger / no PAT is needed

The gate validates the fixed tip **in the same run**. The autofix push uses the default
`GITHUB_TOKEN`, which deliberately starts **no** new workflow run — so there is no loop, no
cancellation, and nothing to wait for. (A re-trigger-based design would need a PAT; this one
does not.)

> The `php-qa-ci.yml` template commits nothing and runs read-only. Here the fixers run
> **before** the gate, and the gate re-validates the fixed tree read-only.

### The auto-fix commit's check

A check belongs to the commit its run started on, and a push made with `GITHUB_TOKEN` starts no
run. The commit autofix pushes therefore has no check, and a required check never arrives on
the pull request's head. The template closes this with a commit status, which GitHub accepts as
a required status check:

1. The `gate` job records the commit it checked out (`git rev-parse HEAD`), in the step right
   after its checkout and before anything from the project runs, as the job output `sha`.
2. The `gate-status` job (`needs: gate`, pull requests only) posts one commit status for that
   commit, with the gate's job name (`QA gate (read-only qa)`) as its context: `success` only
   when the gate's result is `success`, `failure` otherwise. It holds `statuses: write` and
   nothing else, checks nothing out and runs no action or project code; every value reaches
   its script as an environment variable.
3. It posts only when that commit differs from the one the run started on (the gate's own check
   is on that one), and not for a pull request from a fork, whose `GITHUB_TOKEN` is read-only
   (Dependabot's pull requests are treated alike, and autofix pushes nothing there). A cancelled
   run (a newer push supersedes it) posts nothing, so it leaves no failure status on a commit
   the newer run replaces. If the status cannot be posted, the head shows no check, as before, and the `gate-status` job fails.

The status context is the gate job's `name`; rename one and the other with it. When you
require the check, choose "any source": the documentation does not say whether a rule tied to
the GitHub Actions app accepts a status posted with `GITHUB_TOKEN`. Confirm it on a real pull
request if your rule names a source.

### Default branch is dynamic (no hardcoded name)

`on:` filters cannot use expressions, so the template triggers on **all** pushes and **guards
the gate** to run — for push events — only on the default branch via
`github.ref_name == github.event.repository.default_branch`. PRs always run. So: PR →
autofix+gate; push to default (post-merge) → gate; push to a feature branch → skipped (its PR
covers it). No double-runs and no branch name baked into the file, which is what makes it safe
to copy verbatim into any repo. (A feature-branch push with no open PR produces an empty
skipped run — cosmetic.)

### Safety

- The autofix write-back runs **only on PRs**, never on push to the default branch — automated
  commits to production branches are never made.
- Requires `permissions: contents: write` on the autofix job (the workflow is `contents: read`
  by default) and Settings → Actions → General → "Read and write permissions".
- A custom composer `bin-dir` (e.g. `bin`) needs no edit: every step runs
  `"$(composer config bin-dir)/qa"`.
- The gate installs the pinned actions-qa-ci bundle with its own step before `qa -t allLints`,
  whose `actionsQa` lane needs it: its `composer install --no-scripts` dispatches no
  post-install event, so the Composer plugin that installs the bundle does not run.
- The gate runs `qa -t allCS`, `qa -t allLints` and `qa -t allStatic` (tests deferred — a
  PHPUnit suite usually needs a DB / services not on the runner). When your suite runs without
  external services, add a tests step plus a `gate.services` block. The `versionPins` check
  fails a shipped template that selects phase groups and leaves one out without a
  `# qa-phase-deferred: <group> - <reason>` comment line.
- **Private first-party deps**: the template ships a guarded "Install SSH deploy keys" step
  that is a no-op unless the `CI_SSH_DEPLOY_BUNDLE` secret is set. If `composer.lock` pins any
  dep to a `github_deploy_*` SSH alias (CI's `GITHUB_TOKEN` can't clone private sibling repos),
  provision the existing **read-only** deploy keys once, from a dev container that holds them:
  `vendor/lts/php-qa-ci/scripts/ci-push-ssh-deploy-bundle.bash` (auto-discovers the aliases from
  `composer.lock`, bundles the keys, sets the secret). `lts/php-qa-ci` itself is public — no key.
- Pre-wired: `PHP_QA_CI_DISABLE_CONFIG_PUSH: 'true'` (workflow env, stops the composer plugins
  failing the read-only gate on config-push drift) and `composer install --no-scripts`.

### Install

```bash
mkdir -p .github/workflows
cp vendor/lts/php-qa-ci/templates/github-actions/qa-autofix.yml .github/workflows/qa.yml
```

## Automated Dependency Updates

PHP-QA-CI includes an `update-deps.yml` workflow that runs daily to automatically update all dependencies:

- Composer dependencies (`composer update`)
- PHARs via PHIVE (`scripts/tool-install.bash update`) -- PHPStan, PHP CS Fixer, Infection, Composer Require Checker, PHPArkitect, Twig CS Fixer, composer-normalize, parallel-lint
- Self-built PHAR rebuild (`composer update --working-dir=build/<tool>` for each manifest, then `scripts/build-phar.bash --all --force`)

If changes are detected, it runs the full QA pipeline. If QA passes, it creates or updates a pull request for someone to read and merge; it does not enable auto-merge. If the run fails, it comments on the open issue labelled `update-deps-failure`, or opens one, so the failure reaches someone.

To add this to your project:

```bash
cp vendor/lts/php-qa-ci/.github/workflows/update-deps.yml .github/workflows/update-deps.yml
```

The workflow checks out your repository's own default branch (it pins no
explicit `ref:`), so the copied file works as-is — no branch edit is required.

See [Continuous Integration](./ci.md) for more details on the available workflows.

## Release automation

Releases cut from `CHANGELOG.md`, the way php-qa-ci releases itself: nobody picks a version and
nobody tags by hand. A green push to the default branch opens, or refreshes, a release pull
request from `chore/release-<default branch>` that moves `## Unreleased` into the next version's
section; merging it publishes a GitHub Release, and its tag, at the commit that wrote the
section. The version comes from the headings used and the project's
[versioning policy](tools/changelog.md#versioning-policies): semantic versioning unless
`qaConfig/qa.php` declares otherwise.

### Install

```bash
mkdir -p .github/workflows .github/actions/approve-held-ci
cp vendor/lts/php-qa-ci/templates/github-actions/release.yml .github/workflows/release.yml
cp vendor/lts/php-qa-ci/templates/github-actions/approve-held-ci/action.yml .github/actions/approve-held-ci/action.yml
```

Both files copy unchanged: the branch comes from the repository's default branch, the release
CLI from `composer config bin-dir`, the PHP version from `composer.json`. php-qa-ci's own
`release.yml` and action are identical copies of these templates, so every php-qa-ci release
runs them.

### What the project needs

- **A `CHANGELOG.md` with an `## Unreleased` section**, and the
  [changelog lane](tools/changelog.md#enabling-it) switched on, so no unrecorded change reaches
  a release.
- **A QA workflow that runs on a push to the default branch.** The release starts when a
  workflow named `CI`, `PHP QA Pipeline` (the `php-qa-ci.yml` template) or `QA` (the
  `qa-autofix.yml` template) completes green on such a push, and acts only once every one of them
  that ran on the commit is green, so two gating workflows cannot release on a split verdict. A QA
  workflow with another name goes in `release.yml`'s `workflows:` and in its `GATING_WORKFLOWS`,
  which must hold the same list. The `php-qa-ci.yml` template runs on a push to `main`, `master`
  and `php8.5`; another default branch goes on its `push` list.
- **A release tag to measure from.** On the default branch the changelog lane judges everything
  since the newest release tag, and fails without one. Tag the release the project continues
  from (`git tag 1.4.2 && git push origin 1.4.2`), or, for a project never released, `0.0.0` on
  the commit its history starts from.
- **A versioning policy, if not semantic versioning.** A breaking change releases the next major
  by default; `withReleaseVersionPolicy()` in `qaConfig/qa.php` sets a tag prefix such as `v` or
  locks the major, as php-qa-ci does.

### Repository settings it relies on

The workflow needs no secret and bypasses no branch protection: `GITHUB_TOKEN` opens the pull
request and creates the release, and a maintainer's merge is the only write to the default
branch.

- **Settings → Actions → General → Workflow permissions**: "Allow GitHub Actions to create and
  approve pull requests" is on
  (`gh api repos/<owner>/<repo>/actions/permissions/workflow` shows
  `can_approve_pull_request_reviews: true`).
- No ruleset targets tags, so `GITHUB_TOKEN` may create the release tag.
- Branch protection on the default branch requires the QA check (strict, so the branch is up to
  date) and, recommended, one approving review: the maintainer's look at the release pull request
  before merging it (`gh pr review <n> --approve`, then `gh pr merge <n> --merge`).
- GitHub holds the `pull_request` CI run of a pull request opened or pushed with `GITHUB_TOKEN`
  (conclusion `action_required`), and only that run satisfies a required check: a run of the
  same commit from another event does not. `release.yml` therefore calls the `approve-held-ci`
  action after opening or updating the release pull request; it waits for the run of the
  workflow that started the release and approves it, which `actions: write` allows. If that step
  fails, approve the run from the pull request's Checks tab.

`changelog-release`, the CLI every step calls, is described in
[docs/tools/changelog.md](tools/changelog.md#releasing-from-the-section).

## Customization

### Project-Specific QA Configuration

Place configuration files in your project's `qaConfig/` directory:

- `qaConfig/qa.php` - Override pipeline settings (a closure adjusting the `QaConfigBuilder`)
- `qaConfig/phpstan.neon` - PHPStan configuration
- `qaConfig/phpunit.xml` - PHPUnit configuration
- `qaConfig/php_cs.php` - PHP CS Fixer rules
- `qaConfig/rector.php` - Rector rules
- `qaConfig/infection.json` - Infection configuration

### Running Specific Tools

#### Via Workflow Dispatch

1. Go to Actions tab
2. Select "PHP QA Pipeline"
3. Click "Run workflow"
4. Select tool from dropdown

#### Via Workflow Modification

```yaml
- name: Run specific tool
  run: '"$(composer config bin-dir)/qa" -t phpstan'
```

### Caching Strategy

The `php-qa-ci.yml` template uses two caches:

- **Composer dependencies** — keyed on `${{ runner.os }}-composer-${{ hashFiles('**/composer.lock') }}`
  (this key does **not** include the PHP version).
- **QA tool cache** (`var/qa/cache`) — keyed on the OS, the PHP version detected, and
  `hashFiles('**/composer.lock')`.

The QA tools' PHARs are not cached: they ship inside the package (`vendor-phar/`), so
`composer install` already put the right versions in place, and a restored cache could only
replace them with older ones.

## Workflow Features

The workflow includes:

- **Dynamic PHP version detection** from composer.json
- **Full-history checkout**, which the opt-in `changelog` lane needs
- **No tool installation step**: the QA PHARs ship inside the package
- **Caching** of Composer downloads and the QA tool cache
- **One run per pull request push**, a read-only token and constant check names, `QA Pipeline`
  and `QA Pipeline on arm64`
- **x86_64 and arm64**: the pipeline runs on `ubuntu-24.04` and `ubuntu-24.04-arm`
- **A scope gate** (`actions-qa scope`): a change of documentation alone skips the pipeline
- **Manual tool selection** via workflow_dispatch
- **Artifact storage** for test results and coverage
- **Extensive inline documentation**

## Troubleshooting

### Common Issues

**"php-qa-ci not installed" error**

```bash
composer require --dev lts/php-qa-ci:dev-php8.5@dev
```

**A required check that never reports**

- The checks to require are `QA Pipeline` and `QA Pipeline on arm64`, the names of the job's
  legs; "PHP QA Pipeline" is the workflow name. A workflow without its arm64 leg never reports
  `QA Pipeline on arm64`: stop requiring it (`scripts/setup-branch-protection.bash --no-arm64`)
- A pull request with merge conflicts starts no `pull_request` run: resolve them
- A push to a default branch not listed under `push: branches:` starts no run: list it

**Out of memory** (default is now 4G for all tools)

```yaml
env:
  phpqaMemoryLimit: 8G
```

**Infection timeout**

```yaml
env:
  useInfection: 0  # Disable mutation testing in CI
```

The shipped template already sets `useInfection` to `0` on a `push` run and `1` on every other
event, so a pull request is mutation-tested and a push to the default branch is not: a full
Infection run there can outlast the job's time limit.

### Debugging Failed Builds

1. Download artifacts from failed run
2. Check `var/qa/` directory contents
3. Reproduce the CI **gate** locally. On GitHub Actions php-qa-ci auto-enables read-only mode, so a
   pending Rector / PHP CS Fixer change fails the run instead of being applied. `CI=true` only
   disables prompts — it does **not** make the run read-only. To reproduce the gate, set
   `QA_READONLY=1`:

```bash
QA_READONLY=1 vendor/bin/qa
```

## Best Practices

1. **Use branch protection** - Require QA checks to pass
2. **Cache aggressively** - Speeds up builds significantly
3. **Skip infection in CI** - Run locally for faster feedback
4. **Commit fixes through the autofix template** - Its gate validates the fixed tip in the same run
5. **Review workflow documentation** - The template has extensive inline comments
6. **Enable update-deps.yml** - Keep dependencies current automatically

## Migration from Travis/Jenkins

### From Travis CI

- Replace `.travis.yml` with `.github/workflows/qa.yml`
- Environment variables work similarly
- Artifacts replace Travis's build artifacts

### From Jenkins

- GitHub Actions is commit-triggered by default
- No need for webhooks or polling
- Use workflow_dispatch for manual triggers

## Integration with Other Services

### Codecov

```yaml
- name: Upload to Codecov
  uses: codecov/codecov-action@303a32d7a59b442fa8d48b6a1cc6825c09c847a5 # v7.1.1
  with:
    files: var/qa/phpunit_logs/coverage.clover
```

### Slack Notifications

```yaml
- name: Slack Notification
  if: failure()
  uses: 8398a7/action-slack@77eaa4f1c608a7d68b38af4e3f739dcd8cba273e # v3.19.0
  with:
    status: ${{ job.status }}
```

An action a project adds is named by the full commit of the release it wants, with the release in
a comment beside it, as the shipped templates do: a tag is a pointer its owner can move.

## References

- [GitHub Actions Documentation](https://docs.github.com/en/actions)
- [shivammathur/setup-php](https://github.com/shivammathur/setup-php)
- [PHP QA CI Documentation](../README.md)
