# A Process started in the background has a lifetime bound of its own

**Identifier**: `phpqaci.unboundedStartedProcess` — opt-in, see [Optional Rules](../tools/phpstan.md#optional-rules)

## What it requires

A Symfony `Process` that a class builds and starts with `->start()` has a command led by `timeout`
with a duration that is not zero, so the operating system ends the child however its starter ended.
Reported, in any class, trait or enum:

- `new Process(...)` or `Process::fromShellCommandline(...)` (matched by short name) started with
  `->start()` on the same local variable, on the same `$this` property in any method of the class,
  or on the construction itself (`new Process(...)->start()`), whose command is not bounded. A chain
  of calls, such as `->setTimeout(null)->start()`, is followed, and so are `??=` and `clone`;
- a local variable counts only while it may still hold that construction: not once it is reassigned
  in the block that holds the `start()` or in one around it, or its name is taken by a closure
  parameter or a `foreach` value. A reassignment in a branch that does not hold the `start()` leaves
  both values possible, even when every branch of an `if`/`else` reassigns, and in a loop an
  assignment after the `start()` reaches it on the next pass;
- a command that is not an array literal, or a shell line that does not begin with `timeout`, since
  it cannot be shown to be bounded; this includes `['sh', '-c', 'timeout 120 ...']`, where the bound
  is inside a string the rule does not parse;
- a shell line with `;`, `|`, `&`, a new line, backticks, `$(`, `<(` or `>(`, each of which runs a
  command the leading `timeout` does not cover, or whose duration is not written as digits, such as
  `$LIMIT`. The redirections `>&` and `<&` are not such operators; `&>` is one, since a POSIX `sh`
  reads it as `&` and then `>`. The line is not parsed, so a quoted or escaped operator is read as
  one, and so is the arithmetic `$((`. `$VAR` and `${VAR}` as arguments are accepted.

The command is the first positional argument, or the one named `command`. A leader of
`/usr/bin/timeout` counts as `timeout`, and so does `gtimeout`, the name Homebrew's coreutils gives
it. A duration of zero (`0`, `0s`, `0.0`, `.0`, or the number
`0`) means no limit and does not bound. A duration that is not a literal, such as a constant cast to
a string, is accepted, since it cannot be read. The value of `-k`, `--kill-after`, `-s` and
`--signal`, bundled (`-vk 5`) or abbreviated (`--kill 5`), is skipped when reading the duration.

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

Lead the command with `timeout` and a kill-after grace, and give `stop()` longer than that grace:

```php
$server = new Process(['timeout', '--kill-after=2', '120', \PHP_BINARY, '-S', $address, $router]);
try {
    $server->start();
    // use the server
} finally {
    $server->stop(5); // longer than --kill-after=2
}
```

The bound lives in the `timeout` process, so anything that sends it SIGKILL removes the bound and
orphans the child. `stop()` sends SIGTERM, which `timeout` passes on, and SIGKILL once its grace is
up: `stop(0)`, `signal(9)` or a grace shorter than `--kill-after` kills `timeout` before it has ended
a child that ignores SIGTERM, or that it has only just been asked to end. Symfony calls `stop(0)`
itself when a `Process` that is still running is destroyed, and when its own timeout expires, so stop
the child explicitly and keep Symfony's timeout longer than the `timeout` duration where the process
is waited on. A descendant that ignores SIGTERM can outlive a child that obeys it; stop such a tree
by its process ids.

Pick a bound well above the longest the child is needed. `timeout` is part of GNU coreutils and
BusyBox; stock macOS has none, so install coreutils there and use the command it provides
(`gtimeout` from Homebrew), or run such code on a system that has it.

## Scope and limits

- The rule applies to all code, not only tests: a child left running is the same defect wherever it
  is started.
- A literal duration has no ceiling; the author's number stands.
- Not followed: a `Process` kept in a static property or an array element, a subclass of `Process`,
  an alias of the variable, a nullsafe `start()`, and a `Process` returned from or passed to a
  helper, because the construction and the `start()` are then on no common name.
- Not followed either: a `Process` built inside a ternary, `??` or `match`, and code outside a class,
  trait or enum. A variable rewritten by destructuring, `catch` or a by-reference argument is read as
  still holding its `Process`. A property is matched by name across the class, whatever it was last
  given.
- Reported although bounded or never started: a local is matched by name across the method,
  closures included, so a `Process` built in an earlier closure is read as reaching a later `start()`
  on the same name outside it; and a branch that reassigns and then returns is still read as reaching
  a `start()` after it. Use another variable name in either case.
- Not matched: a child started without Symfony `Process` (`proc_open`, `popen`, a shell `&`).
