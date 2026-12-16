<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ProcessStopCallFinder;
use LTS\PHPQA\Tests\Support\PhpstanPrinter;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Expression;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The printer PHPStan's own container supplies is pinned in RequireProcessStopOnThrowRuleTest,
 * which runs inside PHPStan's container.
 *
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

        self::assertSame(['$process'], new ProcessStopCallFinder(PhpstanPrinter::get())->receiversStoppedBy([new Expression($call)]));
    }
}
