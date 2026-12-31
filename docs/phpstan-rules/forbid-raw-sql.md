# `phpqaci.rawSql` — no SQL built from strings

**Rules**: `ForbidRawSqlRule`, `ForbidRawSqlBuiltVariableRule`
**Bundle**: [`rules-default.neon`](../../rules-default.neon) (always on)

## What fires

String concatenation, an interpolated string, `sprintf()`, `vsprintf()`, `implode()`, `join()`,
`str_replace()` or `strtr()` anywhere inside the SQL argument of a method that takes SQL. That is the first
argument, or the one named `sql`, `query` or `statement`; bound values and options are not judged.

| Receiver type                     | Methods                                                             |
| --------------------------------- | ------------------------------------------------------------------- |
| `PDO`                             | `exec`, `prepare`, `query`                                          |
| `mysqli`                          | `execute_query`, `multi_query`, `prepare`, `query`, `real_query`    |
| `Doctrine\DBAL\Connection`        | `executeQuery`, `executeStatement`, `prepare`, `fetch*`, `iterate*` |
| `Doctrine\DBAL\Driver\Connection` | `exec`, `prepare`, `query`                                          |

Subclasses count, and so does a receiver that may also be `null` or `false`. The receiver's type decides: another class's
`prepare()` is not judged, nor is a receiver PHPStan cannot type. The rule walks the whole argument
expression, so any of these nested inside a ternary, a function call or a further concatenation is
found too.

A statement put together in a variable first is reported at the call: the variable was appended to
with `.=`, or assigned any of the above, earlier in the same function. That is read by line, not by
control flow, so a variable later reset to a literal is still reported; a closure's variables count
as its enclosing function's. A statement built in a
property, an array element or another function is not traced.

```php
$conn->executeQuery('SELECT * FROM orders WHERE customer_id = ' . $customerId);
$conn->prepare('SELECT * FROM ' . $table . ' WHERE status = ?');
$sql = 'SELECT * FROM orders WHERE id = ';
$sql .= $orderId;
$conn->executeQuery($sql);
```

## Why this is a hazard

SQL injection (OWASP A03). Any concatenated value becomes SQL syntax rather than data, so a value
containing a quote, a semicolon or a comment marker changes what the statement does.

The rule flags concatenation regardless of what is being concatenated, including values that look
obviously safe at the point you write them. That is deliberate. `$customerId` is an `int` today and
becomes a `string` when the column changes; the constant you interpolated becomes a config value;
the private method gains a public caller. The pattern is what makes each of those a vulnerability
later, so the pattern is what gets caught, rather than an attempt to judge each value's provenance.

## The correct construction

**Use placeholders and pass the values separately:**

```php
$conn->executeQuery(
    'SELECT * FROM orders WHERE customer_id = :customerId AND status = :status',
    ['customerId' => $customerId, 'status' => $status],
);
```

Positional placeholders work equally well:

```php
$stmt = $conn->prepare('SELECT * FROM orders WHERE customer_id = ?');
$stmt->bindValue(1, $customerId, ParameterType::INTEGER);
```

**Use the query builder** where the query is assembled conditionally, which is where concatenation
is most tempting:

```php
$qb = $conn->createQueryBuilder()
    ->select('*')
    ->from('orders')
    ->where('customer_id = :customerId')
    ->setParameter('customerId', $customerId);

if (null !== $status) {
    $qb->andWhere('status = :status')->setParameter('status', $status);
}
```

**Use DQL or the ORM** where the operation is over entities rather than rows. Doctrine parameterises
throughout, so the hazard does not arise.

## Identifiers cannot be parameterised

A placeholder binds a **value**. Table names, column names and sort directions cannot be bound, and
that is the one case where the rule is pointing at something a placeholder will not fix.

Resolve the identifier against a fixed allow-list rather than interpolating it:

```php
$sortable = ['created_at' => 'created_at', 'total' => 'total_amount'];
$column   = $sortable[$requestedSort] ?? throw new \InvalidArgumentException('unsortable column');

$qb->orderBy($column, 'ASC' === $direction ? 'ASC' : 'DESC');
```

The value reaching the query comes from the map, not from the request. The request only chooses
which entry. That is the whole technique, and it holds for any identifier a user can influence.

## If you believe an instance is legitimate

Put it in `ignoreErrors` in the project's `phpstan.neon` with a path and this identifier, where it
is visible and can be reviewed. Inline `@phpstan-ignore` is banned by `phpqaci.inlinePhpstanIgnore`.

Before doing that, check the allow-list technique above, which resolves most of the cases that
appear irreducible at first look.
