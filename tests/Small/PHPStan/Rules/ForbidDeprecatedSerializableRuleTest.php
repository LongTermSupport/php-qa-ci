<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidDeprecatedSerializableRule;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ForbidDeprecatedSerializableRule::class)]
#[Small]
final class ForbidDeprecatedSerializableRuleTest extends TestCase
{
    use ScopeStubTrait;

    private const string SERIALIZABLE = 'Serializable';

    private const string OTHER = 'Countable';

    private ForbidDeprecatedSerializableRule $rule;

    protected function setUp(): void
    {
        $this->rule = new ForbidDeprecatedSerializableRule();
    }

    #[Test]
    public function getNodeTypeCoversInterfacesToo(): void
    {
        self::assertSame(ClassLike::class, $this->rule->getNodeType());
    }

    /** Every class implementing it would be a Serializable, with no `implements Serializable` to see. */
    #[Test]
    public function interfaceExtendingSerializableIsFlagged(): void
    {
        $interface = new Interface_('Storable', ['extends' => [new Name(self::SERIALIZABLE)]]);
        $errors    = $this->rule->processNode($interface, $this->scopeResolvingTo(self::SERIALIZABLE));

        self::assertCount(1, $errors);
        self::assertSame(
            'Interface Storable extends the deprecated Serializable interface (PHP 8.1). '
            . 'Use __serialize() and its counterpart magic methods instead. '
            . 'Remove "extends Serializable" and the legacy serialization methods.',
            $errors[0]->getMessage(),
        );
        self::assertSame(ForbidDeprecatedSerializableRule::IDENTIFIER, $errors[0]->getIdentifier());
    }

    #[Test]
    public function interfaceExtendingAnotherInterfaceAndATraitAreNotFlagged(): void
    {
        $scope = $this->scopeResolvingTo(self::OTHER);

        self::assertSame([], $this->rule->processNode(new Interface_('Sized', ['extends' => [new Name(self::OTHER)]]), $scope));
        self::assertSame([], $this->rule->processNode(new Trait_('Helps'), $scope));
    }

    #[Test]
    public function classImplementingSerializableIsFlagged(): void
    {
        $class  = new Class_('LegacyDto', ['implements' => [new Name(self::SERIALIZABLE)]]);
        $errors = $this->rule->processNode($class, $this->scopeResolvingTo(self::SERIALIZABLE));

        self::assertCount(1, $errors);
        self::assertStringContainsString('Class LegacyDto implements the deprecated Serializable interface', $errors[0]->getMessage());
        self::assertSame(ForbidDeprecatedSerializableRule::IDENTIFIER, $errors[0]->getIdentifier());
    }

    #[Test]
    public function classImplementingAnotherInterfaceIsNotFlagged(): void
    {
        $class = new Class_('Money', ['implements' => [new Name(self::OTHER)]]);

        self::assertSame([], $this->rule->processNode($class, $this->scopeResolvingTo(self::OTHER)));
    }

    #[Test]
    public function classWithNoInterfacesIsNotFlagged(): void
    {
        $class = new Class_('Plain', []);

        self::assertSame([], $this->rule->processNode($class, $this->scopeResolvingTo('Whatever')));
    }

    #[Test]
    public function anonymousClassImplementingSerializableIsReportedWithAnonymousName(): void
    {
        $class  = new Class_(null, ['implements' => [new Name(self::SERIALIZABLE)]]);
        $errors = $this->rule->processNode($class, $this->scopeResolvingTo(self::SERIALIZABLE));

        self::assertCount(1, $errors);
        self::assertStringContainsString('Class anonymous implements', $errors[0]->getMessage());
    }

    private function scopeResolvingTo(string $resolved): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('resolveName')->willReturn($resolved);

        return $scope;
    }
}
