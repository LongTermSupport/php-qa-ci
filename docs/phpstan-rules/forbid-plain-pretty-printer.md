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

Take PHPStan's own printer by constructor injection and let PHPStan's container supply it. The
printer extends the plain one and knows PHPStan's node types:

```php
use PHPStan\Node\Printer\Printer;

public function __construct(private Printer $printer)
{
}
```

Register the class as a service in the rule bundle's neon, so the container wires the printer in.
Do not write `new Printer()` in your own code: PHPStan's backward-compatibility rule
`phpstanApi.constructor` flags it, because the class is not covered by the promise. The printer
has the same `prettyPrintExpr()` and `prettyPrint()` methods as the plain one, and the printed
text of every ordinary expression is identical, so receivers compared as strings still compare
equal. A test builds the collector with the printer from PHPStan's container
(`self::getContainer()->getByType(Printer::class)`); test code may use a plain printer as a
stand-in, which is why the rule skips it.

## Limits

The rule decides by namespace, not by what the class implements: a rule or collector that lives
outside a `PHPStan` namespace is not covered. Only a plain printer built with `new` is flagged: a
subclass of `Standard`, an anonymous class extending it and a printer built through a factory are
not.

## Implementation

[`ForbidPlainPrettyPrinterRule`](../../src/PHPStan/Rules/ForbidPlainPrettyPrinterRule.php),
tested by
[`ForbidPlainPrettyPrinterRuleTest`](../../tests/Small/PHPStan/Rules/ForbidPlainPrettyPrinterRuleTest.php).
