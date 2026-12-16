# `phpqaci.plainPrettyPrinter` — print nodes with PHPStan's printer

**Rule**: `ForbidPlainPrettyPrinterRule`
**Bundle**: [`rules-default.neon`](../../rules-default.neon) (always on)

## What fires

`new PhpParser\PrettyPrinter\Standard()` in a class declared under a namespace that has a
`PHPStan` segment, where a project keeps its PHPStan rules, collectors and their helpers.
Segments are compared whole: `App\MyPHPStanTools` is not one.

```php
namespace App\PHPStan\Rules;

final class MyCollector implements Collector
{
    private Standard $printer;

    public function __construct()
    {
        $this->printer = new Standard();   // fires
    }
}
```

## Why this is a hazard

PHPStan puts node types of its own into the expressions it rewrites once its bleeding-edge
toggles are on (`PHPStan\Node\Expr\TypeExpr` is one). A plain php-parser printer has no method
for them, so printing such an expression stops the whole analysis with an internal error:

```text
Internal error: Call to undefined method PhpParser\PrettyPrinter\Standard::pPHPStan_Node_TypeExpr()
```

The code analyses cleanly without the setting and aborts with it, so the defect stays hidden
until a consumer turns bleeding edge on, and then no file can be analysed at all.

## The correct construction

Print with PHPStan's own printer, which extends the plain one and knows its node types:

```php
use PHPStan\Node\Printer\Printer;

$this->printer = new Printer();
```

## Limits

The rule decides by namespace, not by what the class implements: a rule or collector that lives
outside a `PHPStan` namespace is not covered.

## Implementation

[`ForbidPlainPrettyPrinterRule`](../../src/PHPStan/Rules/ForbidPlainPrettyPrinterRule.php),
tested by
[`ForbidPlainPrettyPrinterRuleTest`](../../tests/Small/PHPStan/Rules/ForbidPlainPrettyPrinterRuleTest.php).
