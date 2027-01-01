# `phpqaci.releasedFreePort` — let the server choose and report its own port

**Rule**: `ForbidReleasedFreePortRule`
**Bundle**: [`rules-default.neon`](../../rules-default.neon) (on by default)

## What fires

A function or method that binds a socket to port 0 (`stream_socket_server()` on an address ending
`:0`, or `socket_bind()` with port 0 or no port), reads the chosen port and closes the socket,
without using it: setting it up, listening, reading its name and checking that it opened are not
uses. The `Safe\` wrappers count as the functions they wrap.

```php
$socket = stream_socket_server('tcp://127.0.0.1:0');
$name   = stream_socket_get_name($socket, false);
fclose($socket);                                   // the port is released here

new Process(['php', '-S', '127.0.0.1:' . $port, $router]); // and bound here, if still free
```

## Why this is a hazard

Between the close and the next bind, any other process can take the port: a parallel test run, or
another helper in the same run. The server then fails to bind. A readiness check that only opens a
TCP connection reaches the other process and reports it ready, so a test fails at random, or passes
against a server it never started.

## The correct construction

Let the server bind port 0 itself and report the port it got, then read that report. PHP's built-in
server writes it to stderr when it starts:

```php
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', $router]);
$server->start();
$server->waitUntil(static function (string $type, string $output) use (&$port): bool {
    if (1 !== preg_match('~\(http://127\.0\.0\.1:([1-9][0-9]*)\) started~', $output, $matches)) {
        return false;
    }
    $port = (int) $matches[1];

    return true;
});
```

Stop the process in a `finally` or in `tearDown()`
([`phpqaci.processStopOnThrow`](require-process-stop-on-throw.md)).

For an address that refuses connections, name a port that nothing is expected to listen on, such as
port 1, rather than releasing a free one.

## What is still allowed

A socket that is used as a server (accepted from, selected on), passed to another function, method
or constructor, returned, stored or put in an array.

## Not seen

An address or port held in a local variable or built by `sprintf()` (a constant, a literal or a
concatenation ending in `:0` is seen), and a socket opened in one function and closed in another.

## If you believe an instance is legitimate

An irreducible case belongs in `ignoreErrors` in the project's `phpstan.neon`, with a path and this
identifier.
