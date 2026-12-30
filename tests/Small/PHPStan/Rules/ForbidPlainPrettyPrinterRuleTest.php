<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidPlainPrettyPrinterRule;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantStringType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ForbidPlainPrettyPrinterRule::class)]
#[UsesClass(TestCodeDetector::class)]
#[Small]
final class ForbidPlainPrettyPrinterRuleTest extends TestCase
{
    use ScopeStubTrait;

    private const string PLAIN = \PhpParser\PrettyPrinter\Standard::class;

    private const string SHORT_NAME = 'Standard';

    private const string PHPSTAN_RULES = 'App\PHPStan\Rules';

    private const string SOURCE_FILE = '/app/src/PHPStan/Rules/Collector.php';

    private ForbidPlainPrettyPrinterRule $rule;

    protected function setUp(): void
    {
        $this->rule = new ForbidPlainPrettyPrinterRule(new TestCodeDetector('/app'));
    }

    #[Test]
    public function getNodeTypeIsNew(): void
    {
        self::assertSame(New_::class, $this->rule->getNodeType());
    }

    #[Test]
    public function aPlainPrinterInAClassUnderAPhpstanNamespaceIsFlagged(): void
    {
        $errors = $this->rule->processNode(new New_(new Name(self::SHORT_NAME)), $this->scope(self::PHPSTAN_RULES, self::PLAIN, self::SOURCE_FILE));

        self::assertCount(1, $errors);
        self::assertStringContainsString(\PHPStan\Node\Printer\Printer::class, $errors[0]->getMessage());
        self::assertSame(ForbidPlainPrettyPrinterRule::IDENTIFIER, $errors[0]->getIdentifier());
        self::assertStringContainsString('node types of its own', $errors[0]->getMessage());
        self::assertStringContainsString('internal error', $errors[0]->getMessage());
    }

    #[Test]
    public function aPlainPrinterInTestCodeIsNotFlagged(): void
    {
        $scope = $this->scope('App\Tests\PHPStan\Rules', self::PLAIN, '/app/tests/PHPStan/Rules/CollectorTest.php');

        self::assertSame([], $this->rule->processNode(new New_(new Name(self::SHORT_NAME)), $scope));
    }

    #[Test]
    public function aPlainPrinterInOrdinaryCodeIsNotFlagged(): void
    {
        self::assertSame([], $this->rule->processNode(new New_(new Name(self::SHORT_NAME)), $this->scope('App\Codegen', self::PLAIN, '/app/src/Codegen/Writer.php')));
    }

    #[Test]
    public function aNamespaceThatOnlyContainsTheWordIsNotAPhpstanNamespace(): void
    {
        self::assertSame([], $this->rule->processNode(new New_(new Name(self::SHORT_NAME)), $this->scope('App\MyPHPStanTools', self::PLAIN, '/app/src/MyPHPStanTools/Writer.php')));
    }

    #[Test]
    public function phpstansOwnPrinterIsNotFlagged(): void
    {
        $scope = $this->scope(self::PHPSTAN_RULES, \PHPStan\Node\Printer\Printer::class, self::SOURCE_FILE);

        self::assertSame([], $this->rule->processNode(new New_(new Name('Printer')), $scope));
    }

    #[Test]
    public function aDynamicClassNameIsNotFlagged(): void
    {
        self::assertSame([], $this->rule->processNode(new New_(new Variable('class')), self::scopeStub()));
    }

    #[Test]
    public function aPrinterNamedByAnExpressionIsFlagged(): void
    {
        $scope = $this->scope(self::PHPSTAN_RULES, self::PLAIN, self::SOURCE_FILE);
        $scope->method('getType')->willReturn(new ConstantStringType(self::PLAIN));

        self::assertCount(1, $this->rule->processNode(new New_(new Variable('class')), $scope));
    }

    #[Test]
    public function aPrinterWrittenInAnotherLetterCaseIsFlagged(): void
    {
        $scope = $this->scope(self::PHPSTAN_RULES, strtolower(self::PLAIN), self::SOURCE_FILE);

        self::assertCount(1, $this->rule->processNode(new New_(new Name('standard')), $scope));
    }

    #[Test]
    public function thePhpstanNamespaceSegmentIsReadInAnyLetterCase(): void
    {
        $scope = $this->scope('App\PhpStan\Rules', self::PLAIN, self::SOURCE_FILE);

        self::assertCount(1, $this->rule->processNode(new New_(new Name(self::SHORT_NAME)), $scope));
    }

    private function scope(string $namespace, string $resolvedName, string $file): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope&Stub
    {
        $scope = self::scopeStub();
        $scope->method('getNamespace')->willReturn($namespace);
        $scope->method('resolveName')->willReturn($resolvedName);
        $scope->method('getFile')->willReturn($file);

        return $scope;
    }
}
