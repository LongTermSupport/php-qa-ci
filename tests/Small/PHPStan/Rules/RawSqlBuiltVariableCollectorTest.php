<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\RawSqlBuiltVariableCollector;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat as AppendAssign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RawSqlBuiltVariableCollector::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Rules\ForbidRawSqlRule::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Rules\ClassNameVariableWriteCollector::class)]
#[Small]
final class RawSqlBuiltVariableCollectorTest extends TestCase
{
    use ScopeStubTrait;

    private const string VARIABLE = 'sql';

    #[Test]
    public function aVariableAppendedToOrAssignedABuiltStringIsRecorded(): void
    {
        $at = ['startLine' => 7];

        foreach ([
            new AppendAssign(new Variable(self::VARIABLE), new String_('a'), $at),
            new Assign(new Variable(self::VARIABLE), new Concat(new String_('a'), new Variable('b')), $at),
        ] as $node) {
            self::assertSame(['::', self::VARIABLE, 7], $this->collect($node));
        }
    }

    #[Test]
    public function aLiteralAPropertyAndAnUnnamedVariableAreNot(): void
    {
        foreach ([
            new Assign(new Variable(self::VARIABLE), new String_('a')),
            new AppendAssign(new PropertyFetch(new Variable('this'), self::VARIABLE), new String_('a')),
            new AppendAssign(new Variable(new Variable('name')), new String_('a')),
            new Variable(self::VARIABLE),
        ] as $node) {
            self::assertNull($this->collect($node));
        }
    }

    /** @return array{string, string, int}|null */
    private function collect(Expr $node): ?array
    {
        return new RawSqlBuiltVariableCollector()->processNode($node, self::scopeStub());
    }
}
