<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidLooseComparisonRule;
use LTS\PHPQA\PHPStan\Rules\ForbidMockingFinalClassRule;
use LTS\PHPQA\PHPStan\Rules\VendoredCodeDetector;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VariadicPlaceholder;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Drives the rule directly with a real ReflectionProvider (over real, already
 * autoloadable classes) and a mocked Scope. This keeps the rule's reliance on
 * ClassReflection (which is final and cannot be doubled) honest — the reflection
 * facts (final/abstract/interface/file location) come from real classes — while
 * avoiding any source fixture that the project's own analysis would have to
 * exclude.
 *
 * @internal
 *
 * @extends RuleTestCase<ForbidMockingFinalClassRule>
 */
#[CoversClass(ForbidMockingFinalClassRule::class)]
#[Medium]
final class ForbidMockingFinalClassRuleTest extends RuleTestCase
{
    use ScopeStubTrait;

    private const string CREATE_MOCK = 'createMock';

    private const string CREATE_STUB = 'createStub';

    private const string CLASS_FETCH = 'class';

    private const string VARIABLE_THIS = 'this';

    // A final class shipped by this project (source lives in src/, not vendor/).
    private const string PROJECT_FINAL = ForbidLooseComparisonRule::class;

    #[Test]
    public function getNodeTypeCoversEveryKindOfCall(): void
    {
        self::assertSame(CallLike::class, $this->getRule()->getNodeType());
    }

    /** PHPUnit declares createStub() static, so both forms are ordinary ways to write it. */
    #[Test]
    #[TestWith(['self'])]
    #[TestWith(['static'])]
    #[TestWith(['parent'])]
    public function aStaticCreateStubOnAProjectFinalClassIsFlagged(string $on): void
    {
        $call = new StaticCall(new Name($on), new Identifier(self::CREATE_STUB), [$this->classArg()]);

        $errors = $this->getRule()->processNode($call, $this->scopeResolvingTo(self::PROJECT_FINAL));

        self::assertCount(1, $errors);
        self::assertSame(
            'Do not createStub() final class ' . self::PROJECT_FINAL . '. Create or find an interface for this class, then createStub() the interface instead. '
            . 'See: Dependency Inversion Principle (SOLID).',
            $errors[0]->getMessage(),
        );
    }

    #[Test]
    public function aStaticCreateStubOnANamedTestCaseIsFlagged(): void
    {
        $call = new StaticCall(new Name('\\' . TestCase::class), new Identifier(self::CREATE_STUB), [$this->classArg()]);

        self::assertCount(1, $this->getRule()->processNode($call, $this->scopeResolvingNames()));
    }

    /** Every shape that names no class to double, or no method to judge. */
    #[Test]
    public function aCallThatNamesNoDoubledClassIsIgnored(): void
    {
        $this_  = new Variable(self::VARIABLE_THIS);
        $mock   = new Identifier(self::CREATE_MOCK);
        $calls  = [
            'not a method call'           => new FuncCall(new Name(self::CREATE_MOCK), [$this->classArg()]),
            'a static call on a value'    => new StaticCall(new Variable('factory'), new Identifier(self::CREATE_STUB), [$this->classArg()]),
            'a class that is not there'   => new StaticCall(new Name('Acme\No\Such'), new Identifier(self::CREATE_STUB), [$this->classArg()]),
            'a method named at runtime'   => new MethodCall($this_, new Variable('method'), [$this->classArg()]),
            'no argument'                 => new MethodCall($this_, $mock),
            'first-class callable'        => new MethodCall($this_, $mock, [new VariadicPlaceholder()]),
            'class of a value'            => new MethodCall($this_, $mock, [new Arg(new ClassConstFetch(new Variable('o'), new Identifier(self::CLASS_FETCH)))]),
            'a constant named at runtime' => new MethodCall($this_, $mock, [new Arg(new ClassConstFetch(new Name(self::PROJECT_FINAL), new Variable('c')))]),
        ];

        foreach ($calls as $shape => $call) {
            self::assertSame([], $this->getRule()->processNode($call, $this->scopeResolvingNames()), $shape);
        }
    }

    /** A factory of the project's own that happens to share the name builds no PHPUnit double. */
    #[Test]
    public function aStaticCreateStubOnAClassThatIsNoTestCaseIsIgnored(): void
    {
        $call = new StaticCall(new Name(\PhpParser\Comment::class), new Identifier(self::CREATE_STUB), [$this->classArg()]);

        self::assertSame([], $this->getRule()->processNode($call, $this->scopeResolvingNames()));
    }

    #[Test]
    public function createMockOnAProjectFinalClassIsFlagged(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, self::PROJECT_FINAL),
            $this->scopeResolvingTo(self::PROJECT_FINAL),
        );

        self::assertCount(1, $errors);
        self::assertStringContainsString('Do not createMock() final class ' . self::PROJECT_FINAL, $errors[0]->getMessage());
        self::assertSame(ForbidMockingFinalClassRule::IDENTIFIER, $errors[0]->getIdentifier());
    }

    #[Test]
    public function createStubOnAProjectFinalClassIsFlagged(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_STUB, self::PROJECT_FINAL),
            $this->scopeResolvingTo(self::PROJECT_FINAL),
        );

        self::assertCount(1, $errors);
        self::assertStringContainsString('Do not createStub() final class', $errors[0]->getMessage());
    }

    #[Test]
    public function mockingAnInterfaceIsAllowed(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, Rule::class),
            $this->scopeResolvingTo(Rule::class),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function mockingAnAbstractClassIsAllowed(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, \PhpParser\NodeAbstract::class),
            $this->scopeResolvingTo(\PhpParser\NodeAbstract::class),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function mockingANonFinalClassIsAllowed(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, \PhpParser\Comment::class),
            $this->scopeResolvingTo(\PhpParser\Comment::class),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function mockingAThirdPartyFinalClassInVendorIsAllowed(): void
    {
        // Small is final, but its source lives under vendor/ — we cannot add an
        // interface to a third-party class, so the rule deliberately skips it.
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, \PHPUnit\Framework\Attributes\Small::class),
            $this->scopeResolvingTo(\PHPUnit\Framework\Attributes\Small::class),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function unknownClassIsSkipped(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall(self::CREATE_MOCK, 'Acme\DefinitelyNotAReal\Clazz'),
            $this->scopeResolvingTo('Acme\DefinitelyNotAReal\Clazz'),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function nonMockMethodIsIgnored(): void
    {
        $errors = $this->getRule()->processNode(
            $this->mockCall('doSomethingElse', self::PROJECT_FINAL),
            $this->scopeResolvingTo(self::PROJECT_FINAL),
        );

        self::assertSame([], $errors);
    }

    #[Test]
    public function dynamicFirstArgumentIsIgnored(): void
    {
        // self::createStub($var) — the argument is not a ::class fetch.
        $call = new MethodCall(new Variable(self::VARIABLE_THIS), new Identifier(self::CREATE_MOCK), [new Arg(new Variable('type'))]);

        self::assertSame([], $this->getRule()->processNode($call, $this->scopeResolvingTo(self::PROJECT_FINAL)));
    }

    #[Test]
    public function classConstantOtherThanClassIsIgnored(): void
    {
        // self::createStub(Foo::SOME_CONST) — not the ::class magic constant.
        $fetch = new ClassConstFetch(new Name(self::PROJECT_FINAL), new Identifier('SOME_CONST'));
        $call  = new MethodCall(new Variable(self::VARIABLE_THIS), new Identifier(self::CREATE_MOCK), [new Arg($fetch)]);

        self::assertSame([], $this->getRule()->processNode($call, $this->scopeResolvingTo(self::PROJECT_FINAL)));
    }

    #[Test]
    public function aProjectOwnedFinalClassWhoseAbsolutePathContainsVendorIsStillFlagged(): void
    {
        // Regression: when the project root itself lives under a /vendor/ path
        // (developing a package in-place inside a consumer's vendor/, the normal
        // way php-qa-ci is worked on), a project-owned class's absolute path
        // contains '/vendor/' yet the class MUST still be flagged. Anchoring on
        // '<cwd>/vendor/' (here an unrelated root, so the class is NOT under it)
        // rather than a bare '/vendor/' substring is exactly what fixes this.
        $rule = new ForbidMockingFinalClassRule(
            $this->createReflectionProvider(),
            new VendoredCodeDetector('/nonexistent/project/root'),
        );

        $errors = $rule->processNode(
            $this->mockCall(self::CREATE_MOCK, self::PROJECT_FINAL),
            $this->scopeResolvingTo(self::PROJECT_FINAL),
        );

        self::assertCount(1, $errors);
    }

    protected function getRule(): Rule
    {
        return new ForbidMockingFinalClassRule(
            $this->createReflectionProvider(),
            new VendoredCodeDetector(\dirname(__DIR__, 4)),
        );
    }

    private function mockCall(string $method, string $className): MethodCall
    {
        $fetch = new ClassConstFetch(new Name('\\' . $className), new Identifier(self::CLASS_FETCH));

        return new MethodCall(new Variable(self::VARIABLE_THIS), new Identifier($method), [new Arg($fetch)]);
    }

    /** `<the project's final class>::class`, as an argument. */
    private function classArg(): Arg
    {
        return new Arg(new ClassConstFetch(new Name('\\' . self::PROJECT_FINAL), new Identifier(self::CLASS_FETCH)));
    }

    /** A scope that resolves every name to itself. */
    private function scopeResolvingNames(): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('resolveName')->willReturnCallback(static fn (Name $name): string => $name->toString());

        return $scope;
    }

    private function scopeResolvingTo(string $className): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('resolveName')->willReturn($className);

        return $scope;
    }
}
