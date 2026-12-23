<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use LTS\PHPQA\PHPStan\Rules\RequireTeardownForCreatedResourceRule;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseDetector;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseScanner;
use LTS\PHPQA\PHPStan\Rules\TeardownAttributeReader;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\CustomTeardown;
use PhpParser\Node\Stmt;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Runs the rule over the fixtures under tests/assets/PHPStan/RequiresTeardown, parsed and
 * name-resolved the way PHPStan hands a class to a rule, with a Scope double for the file.
 * Each case names the fixture and the exact findings, identifier and line, so a rule that
 * reports nothing fails every flagged case and a rule that reports too much fails every
 * clean one.
 *
 * @internal
 */
#[CoversClass(RequireTeardownForCreatedResourceRule::class)]
#[UsesClass(ResourceReleaseDetector::class)]
#[UsesClass(ResourceReleaseScanner::class)]
#[UsesClass(TeardownAttributeReader::class)]
#[UsesClass(TestCodeDetector::class)]
#[UsesClass(CreatorCallDto::class)]
#[UsesClass(RequiresTeardown::class)]
#[Small]
final class RequireTeardownForCreatedResourceRuleTest extends TestCase
{
    use ScopeStubTrait;

    private const string REPO_ROOT = __DIR__ . '/../../../..';

    private const string FIXTURES = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardown/';

    private const string UNRELEASED = 'phpqaci.resourceWithoutTeardown';

    private const string RAW = 'phpqaci.rawResourceCreation';

    private const string NEVER_RELEASED = 'NeverReleased.php';

    public function testItIsRegisteredOnClassNodes(): void
    {
        self::assertSame(Class_::class, $this->rule()->getNodeType());
    }

    public function testTheIdentifiersAreTheDocumentedOnes(): void
    {
        self::assertSame(self::UNRELEASED, RequireTeardownForCreatedResourceRule::IDENTIFIER);
        self::assertSame(self::RAW, RequireTeardownForCreatedResourceRule::RAW_CREATION_IDENTIFIER);
    }

    /**
     * @return iterable<string, array{string, list<array{string, int}>}>
     */
    public static function provideFixtures(): iterable
    {
        yield 'never released, by a static creator, a constructor and a static teardown' => [
            self::NEVER_RELEASED,
            [[self::UNRELEASED, 17], [self::UNRELEASED, 23], [self::UNRELEASED, 28]],
        ];

        yield 'released only on the success path' => ['ReleasedOnlyOnSuccess.php', [[self::UNRELEASED, 16]]];

        yield 'released in a finally, directly, statically and through a method of the class' => ['ReleasedInFinally.php', []];

        yield 'a finally that ends before the creation' => ['FinallyBeforeCreation.php', [[self::UNRELEASED, 23]]];

        yield 'a registrar called before the creation' => ['RegistrarBeforeCreation.php', [[self::UNRELEASED, 20]]];

        yield 'a registrar called after the creation' => ['RegistrarAfterCreation.php', []];

        yield 'created in setUp and released in tearDown' => ['SetUpTearDownPair.php', []];

        yield 'created in a test method while the class has a tearDown' => ['LocalCreationWithClassTearDown.php', [[self::UNRELEASED, 24]]];

        yield 'raw creation never dropped, plain and interpolated' => [
            'RawCreateWithoutTeardown.php',
            [[self::RAW, 19], [self::RAW, 24]],
        ];

        yield 'raw creation dropped in a finally, by a teardown method and in tearDown' => ['RawCreateWithFinallyDrop.php', []];

        yield 'an attributed creator in the test class, and its released use' => ['CreatorWrapper.php', []];
    }

    /**
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('provideFixtures')]
    public function testItReportsExactlyTheUnreleasedCreations(string $fixture, array $expected): void
    {
        self::assertSame($expected, $this->findings($this->rule(), self::FIXTURES . $fixture));
    }

    public function testItReadsAProjectDefinedAttributeWhenConfigured(): void
    {
        $rule = $this->rule(teardownAttributes: [RequiresTeardown::class, CustomTeardown::class]);

        self::assertSame(
            [[self::UNRELEASED, 17], [self::UNRELEASED, 23], [self::UNRELEASED, 28], [self::UNRELEASED, 38]],
            $this->findings($rule, self::FIXTURES . self::NEVER_RELEASED),
        );
    }

    public function testAConfiguredRegistrarReleasesTheCreation(): void
    {
        $code = <<<'PHP_WRAP'
            <?php
            namespace Acme\App\Tests;
            use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\ScratchDatabase;
            final class RegistersCleanup
            {
                public function testIt(): void
                {
                    $database = ScratchDatabase::create();
                    \Acme\App\Tests\Cleanup::defer($database);
                }
            }
            PHP_WRAP;

        self::assertSame([[self::UNRELEASED, 8]], $this->findingsForCode($this->rule(), $code));
        self::assertSame([], $this->findingsForCode($this->rule(registrars: ['\Acme\App\Tests\Cleanup::defer']), $code));
    }

    public function testConfiguredHooksPairACreationWithItsRelease(): void
    {
        $code = <<<'PHP_WRAP'
            <?php
            namespace Acme\App\Tests;
            use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\ScratchDatabase;
            final class CustomHooks
            {
                private ScratchDatabase $database;
                public function before(): void
                {
                    $this->database = ScratchDatabase::create();
                }
                public function after(): void
                {
                    $this->database->drop();
                }
            }
            PHP_WRAP;

        self::assertSame([[self::UNRELEASED, 9]], $this->findingsForCode($this->rule(), $code));
        self::assertSame([], $this->findingsForCode($this->rule(setupHooks: ['before'], teardownHooks: ['after']), $code));
    }

    public function testAConfiguredRawTeardownMethodReleasesARawCreation(): void
    {
        $code = <<<'PHP_WRAP'
            <?php
            namespace Acme\App\Tests;
            final class RawWithHelper
            {
                public function testIt(\PDO $connection): void
                {
                    $connection->query('CREATE DATABASE scratch');
                    try {
                    } finally {
                        $this->wipe($connection);
                    }
                }
            }
            PHP_WRAP;

        self::assertSame([[self::RAW, 7]], $this->findingsForCode($this->rule(), $code));
        self::assertSame([], $this->findingsForCode($this->rule(rawTeardownMethods: ['wipe']), $code));
    }

    public function testProductionCodeIsNotJudged(): void
    {
        $file = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardownProduction/ProvisionsADatabase.php';
        $rule = new RequireTeardownForCreatedResourceRule(new TestCodeDetector('/elsewhere'));

        self::assertSame([], $this->findings($rule, $file));
        self::assertSame(
            [[self::RAW, 20], [self::UNRELEASED, 22]],
            $this->findings($this->rule(), $file),
            'The same code under the project tests/ is judged, so the exemption is the code being production code',
        );
    }

    public function testAnAnonymousClassIsSkipped(): void
    {
        $class = new NodeFinder()->findFirstInstanceOf(
            $this->parse('<?php $x = new class { public function testIt(): void { \Acme\Db::create(); } };'),
            Class_::class,
        );
        self::assertInstanceOf(Class_::class, $class);

        self::assertSame([], $this->rule()->processNode($class, $this->scopeFor(self::REPO_ROOT . '/tests/Anon.php')));
    }

    public function testTheMessageNamesTheCreatorAndItsTeardown(): void
    {
        $errors = $this->errorsFor($this->rule(), self::FIXTURES . 'ReleasedOnlyOnSuccess.php');

        self::assertCount(1, $errors);
        self::assertStringContainsString('ScratchDatabase::create()', $errors[0]->getMessage());
        self::assertStringContainsString('drop()', $errors[0]->getMessage());
    }

    /**
     * @param list<string> $teardownAttributes
     * @param list<string> $setupHooks
     * @param list<string> $teardownHooks
     * @param list<string> $registrars
     * @param list<string> $rawTeardownMethods
     */
    private function rule(
        array $teardownAttributes = [RequiresTeardown::class],
        array $setupHooks = ['setUp', 'setUpBeforeClass'],
        array $teardownHooks = ['tearDown', 'tearDownAfterClass'],
        array $registrars = ['register_shutdown_function'],
        array $rawTeardownMethods = ['dropDatabase', 'dropSchema'],
    ): RequireTeardownForCreatedResourceRule {
        return new RequireTeardownForCreatedResourceRule(
            new TestCodeDetector(self::REPO_ROOT),
            $teardownAttributes,
            $setupHooks,
            $teardownHooks,
            $registrars,
            ['Tests'],
            $rawTeardownMethods,
        );
    }

    /**
     * @return list<array{string, int}>
     */
    private function findings(RequireTeardownForCreatedResourceRule $rule, string $file): array
    {
        return self::pairs(...$this->errorsFor($rule, $file));
    }

    /**
     * @return list<array{string, int}>
     */
    private function findingsForCode(RequireTeardownForCreatedResourceRule $rule, string $code): array
    {
        $class = new NodeFinder()->findFirstInstanceOf($this->parse($code), Class_::class);
        self::assertInstanceOf(Class_::class, $class);

        return self::pairs(...$rule->processNode($class, $this->scopeFor(self::REPO_ROOT . '/tests/Inline.php')));
    }

    /**
     * @return list<array{string, int}>
     */
    private static function pairs(IdentifierRuleError ...$errors): array
    {
        return array_values(array_map(
            static fn (IdentifierRuleError $error): array => [$error->getIdentifier(), $error->getLine() ?? 0],
            $errors,
        ));
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function errorsFor(RequireTeardownForCreatedResourceRule $rule, string $file): array
    {
        $class = new NodeFinder()->findFirstInstanceOf($this->parse(\Safe\file_get_contents($file)), Class_::class);
        self::assertInstanceOf(Class_::class, $class);

        return $rule->processNode($class, $this->scopeFor($file));
    }

    /**
     * @return list<Stmt>
     */
    private function parse(string $code): array
    {
        $nodes = new ParserFactory()->createForHostVersion()->parse($code) ?? [];

        return array_values(new NodeTraverser(new NameResolver())->traverse($nodes));
    }

    private function scopeFor(string $file): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('getFile')->willReturn($file);

        return $scope;
    }
}
