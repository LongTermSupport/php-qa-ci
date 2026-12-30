<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect;

use LTS\PHPQA\Arkitect\ArkitectRuleDump;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the child process says about one rule object. Loading a real entry
 * config with the phar is tests/Large/Arkitect/ActiveRulesListerArkitectTest.php.
 *
 * @internal
 */
#[CoversClass(ArkitectRuleDump::class)]
#[Small]
final class ArkitectRuleDumpTest extends TestCase
{
    #[Test]
    public function aRuleIsDescribedByItsBecauseClauseAndItsExpressions(): void
    {
        $expression = new class {
            /** @var list<string> */
            private array $namespaces = ['App\Controller'];

            private int $depth = 2;

            public function read(): string
            {
                return $this->namespaces[0] . $this->depth;
            }
        };
        $rule = $this->rule('controllers are found', $expression);

        $described = ArkitectRuleDump::describe($rule, $rule);

        self::assertCount(1, $described, 'one rule added to two class sets is one rule');
        self::assertSame('controllers are found', $described[0]['because']);
        self::assertStringContainsString('(["App\Controller"], 2)', $described[0]['that'][0]);
        self::assertSame($described[0]['that'], $described[0]['should']);
    }

    #[Test]
    public function aRuleOfAnUnknownShapeIsStillListed(): void
    {
        $rule = new class {
        };

        $described = ArkitectRuleDump::describe($rule);

        self::assertNull($described[0]['because']);
        self::assertSame($rule::class, $described[0]['class']);
        self::assertSame([], $described[0]['that']);
    }

    private function rule(string $because, object $expression): object
    {
        $collection = new readonly class($expression) {
            /** @var list<object> */
            private array $expressions;

            public function __construct(object $expression)
            {
                $this->expressions = [$expression];
            }

            /** @return list<object> */
            public function all(): array
            {
                return $this->expressions;
            }
        };

        return new readonly class($because, $collection) {
            public function __construct(private string $because, private object $thats)
            {
                $this->shoulds = $thats;
            }

            private object $shoulds;

            /** @return array{string, object, object} */
            public function parts(): array
            {
                return [$this->because, $this->thats, $this->shoulds];
            }
        };
    }
}
