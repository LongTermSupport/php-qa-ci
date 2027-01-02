<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyReader;
use LTS\PHPQA\PHPStan\Rules\CacheKeyVariableWriteCollector;
use LTS\PHPQA\PHPStan\Rules\ClassNameVariableWriteCollector;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\StringType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CacheKeyVariableWriteCollector::class)]
#[UsesClass(CacheKeyReader::class)]
#[UsesClass(ClassNameVariableWriteCollector::class)]
#[Small]
final class CacheKeyVariableWriteCollectorTest extends TestCase
{
    use ScopeStubTrait;

    private const string KEY = 'key';

    private const string OTHER = 'other';

    #[Test]
    public function anAssignmentReplacesTheValueEvenWithNothingReserved(): void
    {
        $assign = new Assign(new Variable(self::KEY), new Variable(self::OTHER), ['startLine' => 7, 'endLine' => 7]);

        self::assertSame(['::f', [self::KEY], 7, ''], $this->collector()->processNode($assign, $this->scope()));
    }

    #[Test]
    public function anAppendOfNothingReservedChangesNothing(): void
    {
        $append = new AppendAssign(new Variable(self::KEY), new Variable(self::OTHER));

        self::assertNull($this->collector()->processNode($append, $this->scope()));
    }

    #[Test]
    public function aWriteToSomethingOtherThanALocalVariableIsNotCollected(): void
    {
        $assign = new Assign(new PropertyFetch(new Variable('this'), self::KEY), new Variable(self::OTHER));

        self::assertNull($this->collector()->processNode($assign, $this->scope()));
    }

    private function collector(): CacheKeyVariableWriteCollector
    {
        return new CacheKeyVariableWriteCollector(self::createStub(ReflectionProvider::class));
    }

    private function scope(): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('getType')->willReturn(new StringType());
        $scope->method('getFunctionName')->willReturn('f');

        return $scope;
    }
}
