<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * What a test creates, it releases on every exit. A creator is a method carrying a teardown
 * attribute (the package's {@see RequiresTeardown}, or a project-defined one whose first
 * argument is the teardown method): it acquires a database, a temp directory, a started
 * process or a booted kernel that outlives the test unless released. A test that fails,
 * throws or is killed before its last line leaves that resource behind, so a server fills
 * with leftovers.
 *
 * In test code only, each call to a creator (a static call whose class is known, or `new X`
 * when X's constructor carries the attribute) in a method of a class is released when, by
 * its own source line:
 *   - a finally of the same method that ends at or after it calls the teardown method;
 *   - a registrar (default `register_shutdown_function`) is called at or after it in the
 *     same method; or
 *   - it is in a setup hook (default setUp, setUpBeforeClass) and a teardown hook of the
 *     class (default tearDown, tearDownAfterClass) calls the teardown method.
 *
 * Responsibilities are split for testability, as for {@see FactorySealedRule}:
 *   - {@see TeardownAttributeReader} reads a creator's teardown method (reflection);
 *   - {@see ResourceReleaseScanner} reads the AST facts of the class;
 *   - {@see ResourceReleaseDetector} decides which code is judged and whether a creation
 *     is released;
 *   - {@see UnreleasedResourceFinder} applies them to a class, for this rule and for its
 *     companion {@see RequireTeardownForRawResourceCreationRule};
 *   - this rule reports.
 *
 * Register via `rules-optional.neon`; every list above is a constructor argument there.
 *
 * @implements Rule<Class_>
 */
final readonly class RequireTeardownForCreatedResourceRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.resourceWithoutTeardown';

    private UnreleasedResourceFinder $finder;

    /**
     * @param list<string> $teardownAttributes   attribute FQCNs that mark a creator; a project that marks
     *                                           production code passes its own attribute here
     * @param list<string> $setupHooks           methods run before the tests, whose creations a teardown hook may release
     * @param list<string> $teardownHooks        methods run after the tests
     * @param list<string> $registrars           functions, or `Class::method` static methods, whose call registers a release
     * @param list<string> $testNamespaceMarkers suffixes of a namespace segment that mark test code
     */
    public function __construct(
        TestCodeDetector $testCodeDetector,
        array $teardownAttributes = UnreleasedResourceFinder::DEFAULT_TEARDOWN_ATTRIBUTES,
        array $setupHooks = ResourceReleaseDetector::DEFAULT_SETUP_HOOKS,
        array $teardownHooks = UnreleasedResourceFinder::DEFAULT_TEARDOWN_HOOKS,
        array $registrars = UnreleasedResourceFinder::DEFAULT_REGISTRARS,
        array $testNamespaceMarkers = ResourceReleaseDetector::DEFAULT_TEST_NAMESPACE_MARKERS,
    ) {
        $this->finder = new UnreleasedResourceFinder(
            $testCodeDetector,
            $teardownAttributes,
            $setupHooks,
            $teardownHooks,
            $registrars,
            $testNamespaceMarkers,
        );
    }

    public function getNodeType(): string
    {
        return Class_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        return array_map(
            static fn (array $creation): IdentifierRuleError => self::error(...$creation),
            $this->finder->unreleasedCreations($node, $scope->getFile()),
        );
    }

    private static function error(CreatorCallDto $call, string $teardown): IdentifierRuleError
    {
        return RuleErrorBuilder::message(
            \sprintf(
                '%s acquires a resource that %s() releases, but this test does not release it on every exit, '
                . 'so a failing, throwing or killed run leaves it behind. Call %s() in a finally that ends after '
                . 'the creation, register a shutdown function right after it, or create it in setUp() and release '
                . 'it in tearDown().',
                $call->describe(),
                $teardown,
                $teardown,
            ),
        )->identifier(self::IDENTIFIER)->line($call->startLine)->build();
    }
}
