<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidPlainPrettyPrinterRule;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ForbidPlainPrettyPrinterRule::class)]
#[Small]
final class ForbidPlainPrettyPrinterRuleTest extends TestCase
{
    use ScopeStubTrait;

    private const string PLAIN = 'PhpParser\PrettyPrinter\Standard';

    private ForbidPlainPrettyPrinterRule $rule;

    protected function setUp(): void
    {
        $this->rule = new ForbidPlainPrettyPrinterRule();
    }

    #[Test]
    public function getNodeTypeIsNew(): void
    {
        self::assertSame(New_::class, $this->rule->getNodeType());
    }

    #[Test]
    public function aPlainPrinterInAClassUnderAPhpstanNamespaceIsFlagged(): void
    {
        $errors = $this->rule->processNode(new New_(new Name('Standard')), $this->scope('App\PHPStan\Rules', self::PLAIN));

        self::assertCount(1, $errors);
        self::assertStringContainsString('PHPStan\Node\Printer\Printer', $errors[0]->getMessage());
        self::assertSame(ForbidPlainPrettyPrinterRule::IDENTIFIER, $errors[0]->getIdentifier());
    }

    #[Test]
    public function aPlainPrinterInOrdinaryCodeIsNotFlagged(): void
    {
        self::assertSame([], $this->rule->processNode(new New_(new Name('Standard')), $this->scope('App\Codegen', self::PLAIN)));
    }

    #[Test]
    public function aNamespaceThatOnlyContainsTheWordIsNotAPhpstanNamespace(): void
    {
        self::assertSame([], $this->rule->processNode(new New_(new Name('Standard')), $this->scope('App\MyPHPStanTools', self::PLAIN)));
    }

    #[Test]
    public function phpstansOwnPrinterIsNotFlagged(): void
    {
        $name = 'PHPStan\Node\Printer\Printer';

        self::assertSame([], $this->rule->processNode(new New_(new Name('Printer')), $this->scope('App\PHPStan\Rules', $name)));
    }

    #[Test]
    public function aDynamicClassNameIsNotFlagged(): void
    {
        $scope = self::scopeStub();

        self::assertSame([], $this->rule->processNode(new New_(new Variable('class')), $scope));
    }

    private function scope(string $namespace, string $resolvedName): Scope
    {
        $scope = self::scopeStub();
        $scope->method('getNamespace')->willReturn($namespace);
        $scope->method('resolveName')->willReturn($resolvedName);

        return $scope;
    }
}
