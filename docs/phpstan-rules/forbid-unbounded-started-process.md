# A Process started in the background has a lifetime bound of its own

**Identifier**: `phpqaci.unboundedStartedProcess` — opt-in, see [Optional Rules](../tools/phpstan.md#optional-rules)

## What it requires

A Symfony `Process` that a class builds and starts with `->start()` has a command led by `timeout`
with a duration that is not zero, so the operating system ends the child however its starter ended.
Reported, in any class, trait or enum:

- `new Process(...)` or `Process::fromShellCommandline(...)` (matched by short name) started with
  `->start()` on the same local variable, on the same `$this` property in any method of the class,
  or on the construction itself (`new Process(...)->start()`), whose command is not bounded;
- a command that is not an array literal, or a shell line that does not begin with `timeout`, since
  it cannot be shown to be bounded; this includes `['sh', '-c', 'timeout 120 ...']`, where the bound
  is inside a string the rule does not parse;
- a shell line with `;`, `|`, `&`, a new line, backticks, `$(`, `<(` or `>(`, each of which runs a
  command the leading `timeout` does not cover, or whose duration is not written as digits, such as
  `$LIMIT`. The redirections `>&` and `<&` are not such operators; `&>` is one, since a POSIX `sh`
  reads it as `&` and then `>`. The line is not parsed, so a quoted or escaped operator is read as
  one, and so is the arithmetic `$((`. `$VAR` and `${VAR}` as arguments are accepted.

The command is the first positional argument, or the one named `command`. A leader of
`/usr/bin/timeout` counts as `timeout`. A duration of `0`, `0s` or `0.0` means no limit and does not
bound. A duration that is not a literal, such as a constant cast to a string, is accepted, since it
cannot be read. The value of `-k`, `--kill-after`, `-s` and `--signal` is skipped when reading the
duration.

Not reported: a `start()` on any other object, and a `Process` that is only `run()`.

## Why

A starter stops its child in a `finally` or a tear-down. When the starter is killed, by a
mutation-test timeout, an out-of-memory kill or a cancelled run, that stop never runs. A child that
is idle, such as a test web server started with `php -S` that waits for a request, is not stopped by
the broken pipe either, so it outlives the run, is adopted by init and runs until the host is
rebooted. Over time they accumulate and hold memory and ports.
[`phpqaci.processStopOnThrow`](require-process-stop-on-throw.md) covers a starter that throws; this
covers one that is killed.

## How to fix

Lead the command with `timeout` and a kill-after grace:

```php
new Process(['timeout', '--kill-after=2', '120', \PHP_BINARY, '-S', $address, $router]);
```

Keep the `finally` that stops the child in the normal case, and pick a bound well above the longest
the child is needed.

## Scope and limits

- The rule applies to all code, not only tests: a child left running is the same defect wherever it
  is started.
- A literal duration has no ceiling; the author's number stands.
- Not followed: a `Process` kept in a static property or an array element, a subclass of `Process`,
  an alias of the variable, a nullsafe `start()`, and a `Process` returned from or passed to a
  helper, because the construction and the `start()` are then on no common name.
- Not matched: a child started without Symfony `Process` (`proc_open`, `popen`, a shell `&`).
