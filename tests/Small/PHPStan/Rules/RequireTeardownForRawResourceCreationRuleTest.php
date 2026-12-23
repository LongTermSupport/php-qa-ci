<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use LTS\PHPQA\PHPStan\Rules\RequireTeardownForRawResourceCreationRule;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseDetector;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseScanner;
use LTS\PHPQA\PHPStan\Rules\TeardownAttributeReader;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use LTS\PHPQA\PHPStan\Rules\UnreleasedResourceFinder;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Runs the raw creation rule over the fixtures under tests/assets/PHPStan/RequiresTeardown,
 * parsed and name-resolved the way PHPStan hands a class to a rule. Each case names the
 * exact findings by line, so a rule that reports nothing fails every flagged case and one
 * that reports too much fails every clean one.
 *
 * @internal
 */
#[CoversClass(RequireTeardownForRawResourceCreationRule::class)]
#[UsesClass(UnreleasedResourceFinder::class)]
#[UsesClass(ResourceReleaseDetector::class)]
#[UsesClass(ResourceReleaseScanner::class)]
#[UsesClass(TeardownAttributeReader::class)]
#[UsesClass(TestCodeDetector::class)]
#[UsesClass(CreatorCallDto::class)]
#[UsesClass(RequiresTeardown::class)]
#[Small]
final class RequireTeardownForRawResourceCreationRuleTest extends TestCase
{
    use ScopeStubTrait;

    private const string REPO_ROOT = __DIR__ . '/../../../..';

    private const string FIXTURES = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardown/';

    private const string RAW = 'phpqaci.rawResourceCreation';

    public function testItIsRegisteredOnClassNodes(): void
    {
        self::assertSame(Class_::class, $this->rule()->getNodeType());
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('provideFixtures')]
    public function testItReportsExactlyTheUnreleasedRawCreations(string $fixture, array $expected): void
    {
        self::assertSame($expected, $this->findings($this->rule(), self::FIXTURES . $fixture));
    }

    /**
     * @return iterable<string, array{string, list<array{string, int}>}>
     */
    public static function provideFixtures(): iterable
    {
        yield 'raw creation never dropped, plain and interpolated' => [
            'RawCreateWithoutTeardown.php',
            [[self::RAW, 19], [self::RAW, 24]],
        ];

        yield 'raw creation dropped in a finally, by a teardown method and in tearDown' => ['RawCreateWithFinallyDrop.php', []];

        yield 'raw creation inside an attributed creator, which its caller releases' => ['CreatorWrapper.php', []];

        yield 'a finally calling a helper that is not a configured teardown method' => ['RawCreateWithHelperTeardown.php', [[self::RAW, 19]]];

        yield "creator calls are the other rule's to report" => ['NeverReleased.php', []];
    }

    public function testAConfiguredRawTeardownMethodReleasesARawCreation(): void
    {
        $rule = new RequireTeardownForRawResourceCreationRule(new TestCodeDetector(self::REPO_ROOT), rawTeardownMethods: ['wipe']);

        self::assertSame([], $this->findings($rule, self::FIXTURES . 'RawCreateWithHelperTeardown.php'));
    }

    public function testProductionCodeIsNotJudged(): void
    {
        $file = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardownProduction/ProvisionsADatabase.php';

        self::assertSame([], $this->findings(new RequireTeardownForRawResourceCreationRule(new TestCodeDetector('/elsewhere')), $file));
        self::assertSame([[self::RAW, 20]], $this->findings($this->rule(), $file));
    }

    public function testTheMessageSaysHowToReleaseIt(): void
    {
        $errors = $this->errorsFor($this->rule(), self::FIXTURES . 'RawCreateWithoutTeardown.php');

        self::assertCount(2, $errors);
        self::assertStringContainsString('#[RequiresTeardown]', $errors[0]->getMessage());
        self::assertStringContainsString('finally', $errors[0]->getMessage());
    }

    private function rule(): RequireTeardownForRawResourceCreationRule
    {
        return new RequireTeardownForRawResourceCreationRule(new TestCodeDetector(self::REPO_ROOT));
    }

    /**
     * @return list<array{string, int}>
     */
    private function findings(RequireTeardownForRawResourceCreationRule $rule, string $file): array
    {
        $pairs = [];
        foreach ($this->errorsFor($rule, $file) as $error) {
            self::assertInstanceOf(LineRuleError::class, $error);
            $pairs[] = [$error->getIdentifier(), $error->getLine()];
        }

        return $pairs;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function errorsFor(RequireTeardownForRawResourceCreationRule $rule, string $file): array
    {
        $nodes = new ParserFactory()->createForHostVersion()->parse(\Safe\file_get_contents($file)) ?? [];
        $class = new NodeFinder()->findFirstInstanceOf(new NodeTraverser(new NameResolver())->traverse($nodes), Class_::class);
        self::assertInstanceOf(Class_::class, $class);

        return $rule->processNode($class, $this->scopeFor($file));
    }

    private function scopeFor(string $file): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('getFile')->willReturn($file);

        return $scope;
    }
}
