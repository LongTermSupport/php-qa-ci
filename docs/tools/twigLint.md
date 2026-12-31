# Twig Lint

**Identifier**: `phpqaci.twigLint`

A Symfony-only check that every Twig template under the configured twig directories parses,
via the project's own `bin/console lint:twig`.

## What it is about

A Twig syntax error only surfaces when the template is rendered, so a broken template in a
rarely used page ships unnoticed until a user hits it. Linting every template on every run
turns that runtime error into a build failure.

## How it runs

- Only on a Symfony project (detected via `symfony.lock`); on any other platform the lane is
  skipped before doing anything.
- In the full pipeline, at the end of the linting phase: it is the only platform lane, appended
  after the shipped linting lanes (see [Platform Detection](../platform-detection.md)).
- It is a platform lane, so it has no `-t` token and runs only as part of the full pipeline or
  the linting phase (`vendor/bin/qa -t allLints`).
- It skips with "Twig Not Installed, nothing to do" when `vendor/symfony/twig-bundle` is not a
  directory.
- It then lists the console's commands (`bin/console`, output captured) and skips with
  "Twig Lint not found in bin/console, skipping" when no `lint:twig` command is registered. A
  console that cannot list its commands (a container that does not boot) fails the lane.
- It skips loudly, with the reason "no template directory of its own", when no configured
  directory exists or every one resolves under the project's `vendor/`; a path under `vendor/`
  is never linted and `lint:twig` never runs on a missing path (see
  [twigCsFixer.md](twigCsFixer.md), which applies the same rule).
- Otherwise it runs `bin/console lint:twig <twigDirectories...>` from the project root, without
  Xdebug. The directories default to `<projectRoot>/templates` and can be changed with
  `withTwigDirectories()` in the project's `qaConfig/qa.php`.
- Any non-zero exit of the linter fails the lane with the identifier trailer.

## How to fix a failure

The linter names the template and line of each syntax error. Fix the template; the lane never
modifies files. The usual causes are a block opened without its closing tag (`{% if %}` with no
`{% endif %}`, `{% block %}` with no `{% endblock %}`), a filter or function no installed extension
registers, and a tag or argument spelt for another Twig major version. Each needs the template
written the way the application's own Twig environment parses it, which is why this lane goes
through `bin/console`.

## Implementation

- Lane: [`TwigLintTool`](../../src/Pipeline/Lane/TwigLintTool.php).
