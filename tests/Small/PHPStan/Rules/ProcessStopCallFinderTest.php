<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ProcessStopCallFinder;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Type\ObjectType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ProcessStopCallFinder::class)]
#[Small]
final class ProcessStopCallFinderTest extends TestCase
{
    #[Test]
    public function aReceiverIsPrintedTheWayItIsWritten(): void
    {
        $call = new MethodCall(new Variable('process'), new Identifier('stop'));

        self::assertSame(['$process'], new ProcessStopCallFinder()->receiversStoppedBy([new Expression($call)]));
    }

    #[Test]
    public function aNodeOnlyPhpstanCreatesIsPrintedWithoutAnInternalError(): void
    {
        // With bleedingEdge on, PHPStan puts its own TypeExpr node into expressions it rewrites.
        $call = new MethodCall(new TypeExpr(new ObjectType(\stdClass::class)), new Identifier('stop'));

        self::assertCount(1, new ProcessStopCallFinder()->receiversStoppedBy([new Expression($call)]));
    }
}
