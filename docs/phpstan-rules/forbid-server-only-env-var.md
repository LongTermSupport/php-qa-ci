# A test sets an environment variable so that it cannot be overridden

**Identifier**: `phpqaci.serverOnlyEnvVar` (rule set: [symfony](../../rules-optional-symfony.neon))

In test code, an assignment to `$_SERVER['<NAME>']` with no write of the same name to `$_ENV`
(or `putenv()`) in the same function or method is reported.

## Why

Symfony reads `$_ENV` before `$_SERVER`. Where `variables_order` contains `E` (PHP's compiled
default when no php.ini is loaded, as in the official Docker images) and `<NAME>` is exported, the
exported value wins. A test that meant to point its kernel at a scratch database then uses the real
one, and nothing reports it.

## The correct construction

Best, give the value to the kernel directly, bound to a container parameter, so the environment
plays no part:

```php
$kernel = new TestKernel('test', true, databaseUrl: $this->scratchDatabaseUrl);
```

Where the environment has to be used, set both:

```php
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $this->scratchDatabaseUrl;
```

## What is not reported

- Names a web server or the CLI sets about a request (`HTTP_*`, `REQUEST_*`, `REMOTE_*`,
  `SERVER_*`, `SCRIPT_*`, `CONTENT_*`, `PHP_*`, `HTTPS`, `QUERY_STRING`, `PATH_INFO`,
  `DOCUMENT_ROOT`), and keys not shaped like an environment variable, such as `argv`.
- A key that is not a constant string.
- Code outside the tests.
