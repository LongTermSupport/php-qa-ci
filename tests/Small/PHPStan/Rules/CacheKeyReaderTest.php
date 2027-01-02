<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyReader;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\StringType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The reading the cache key rules share, without an analysis around it; which receivers and
 * calls are judged is proved by the rules' own tests.
 *
 * @internal
 */
#[CoversClass(CacheKeyReader::class)]
#[Small]
final class CacheKeyReaderTest extends TestCase
{
    #[Test]
    public function onlyTheWrittenPartsAreReadAndEachCharacterIsNamedOnce(): void
    {
        $key = new Concat(new Concat(new String_('a:'), new Variable('unknown')), new String_(':b{'));

        self::assertSame('{:', new CacheKeyReader()->reservedIn($key, $this->scope()));
    }

    #[Test]
    public function aValueThatCannotBeKnownIsNotJudged(): void
    {
        self::assertSame('', new CacheKeyReader()->reservedIn(new Variable('unknown'), $this->scope()));
    }

    #[Test]
    public function aCallOfAnotherMethodPassesNoKey(): void
    {
        $call = new MethodCall(new Variable('cache'), 'clear');

        self::assertSame([], new CacheKeyReader()->keysOf($call, $this->scope()));
    }

    private function scope(): Scope
    {
        $scope = self::createStub(Scope::class);
        $scope->method('getType')->willReturnCallback(
            static fn (Expr $expr): StringType => $expr instanceof String_
                ? new ConstantStringType($expr->value)
                : new StringType(),
        );

        return $scope;
    }
}
