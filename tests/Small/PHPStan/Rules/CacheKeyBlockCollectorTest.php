<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyBlockCollector;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Nop;
use PHPStan\Analyser\Scope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CacheKeyBlockCollector::class)]
#[Small]
final class CacheKeyBlockCollectorTest extends TestCase
{
    #[Test]
    public function aBranchSpansItsOwnStatementsOnly(): void
    {
        $body = new Nop(['startLine' => 4, 'endLine' => 5]);
        $if   = new If_(new Variable('x'), ['stmts' => [$body]], ['startLine' => 3, 'endLine' => 9]);

        self::assertSame([false, 4, 5], new CacheKeyBlockCollector()->processNode($if, self::createStub(Scope::class)));
    }

    #[Test]
    public function aClosureSpansItselfAndIsMarkedAsOne(): void
    {
        $arrow = new ArrowFunction(['expr' => new Variable('x')], ['startLine' => 2, 'endLine' => 3]);

        self::assertSame([true, 2, 3], new CacheKeyBlockCollector()->processNode($arrow, self::createStub(Scope::class)));
    }

    #[Test]
    public function anythingElseIsNotCollected(): void
    {
        self::assertNull(new CacheKeyBlockCollector()->processNode(new Variable('x'), self::createStub(Scope::class)));
    }
}
