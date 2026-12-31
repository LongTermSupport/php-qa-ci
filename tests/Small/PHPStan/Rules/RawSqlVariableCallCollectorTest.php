<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\RawSqlVariableCallCollector;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\ObjectType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 */
#[CoversClass(RawSqlVariableCallCollector::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Rules\ForbidRawSqlRule::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Rules\ClassNameVariableWriteCollector::class)]
#[Small]
final class RawSqlVariableCallCollectorTest extends PHPStanTestCase
{
    use ScopeStubTrait;

    private const string VARIABLE = 'sql';

    private const string METHOD = 'query';

    #[Test]
    public function anSqlCallTakingAVariableIsRecorded(): void
    {
        $call = new MethodCall(new Variable('pdo'), new Identifier(self::METHOD), [new Arg(new Variable(self::VARIABLE))], ['startLine' => 9]);

        self::assertSame(['::', self::VARIABLE, 9, self::METHOD, null], $this->collect($call));
    }

    #[Test]
    public function aLiteralStatementAndAnotherMethodAreNot(): void
    {
        $receiver = new Variable('pdo');

        self::assertNull($this->collect(new MethodCall($receiver, new Identifier(self::METHOD), [new Arg(new String_('SELECT 1'))])));
        self::assertNull($this->collect(new MethodCall($receiver, new Identifier('quote'), [new Arg(new Variable(self::VARIABLE))])));
        self::assertNull($this->collect(new MethodCall($receiver, new Variable('method'), [new Arg(new Variable(self::VARIABLE))])));
    }

    /** @return array{string, string, int, string, string|null}|null */
    private function collect(MethodCall $call): ?array
    {
        $scope = self::scopeStub();
        // Named as a string: the class itself would make ext-pdo a dependency of this package.
        $scope->method('getType')->willReturn(new ObjectType('PDO'));

        return new RawSqlVariableCallCollector()->processNode($call, $scope);
    }
}
