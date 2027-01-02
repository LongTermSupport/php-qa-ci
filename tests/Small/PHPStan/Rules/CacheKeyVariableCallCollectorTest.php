<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyReader;
use LTS\PHPQA\PHPStan\Rules\CacheKeyVariableCallCollector;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Type\StringType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(CacheKeyVariableCallCollector::class)]
#[UsesClass(CacheKeyReader::class)]
#[Small]
final class CacheKeyVariableCallCollectorTest extends TestCase
{
    #[Test]
    public function aCallThatTakesNoCacheKeyIsNotCollected(): void
    {
        $scope = self::createStub(Scope::class);
        $scope->method('getType')->willReturn(new StringType());

        $call = new MethodCall(new Variable('cache'), 'clear', [new Arg(new Variable('key'))]);

        self::assertNull(new CacheKeyVariableCallCollector()->processNode($call, $scope));
    }

    #[Test]
    public function aCallByADynamicNameIsNotCollected(): void
    {
        $call = new MethodCall(new Variable('cache'), new Variable('method'));

        self::assertNull(new CacheKeyVariableCallCollector()->processNode($call, self::createStub(Scope::class)));
    }
}
