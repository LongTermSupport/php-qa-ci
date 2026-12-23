<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A database or schema a test creates with raw SQL is dropped on every exit. In test code, a
 * string holding `CREATE DATABASE` or `CREATE SCHEMA` (any case) that is not an argument to a
 * creator marked with a teardown attribute is released only by a finally that ends at or
 * after it and calls a configured teardown method (default `dropDatabase`, `dropSchema`) or
 * holds a `DROP DATABASE`/`DROP SCHEMA` string, a registrar called at or after it, or, for a
 * creation in a setup hook, a teardown hook of the class that does the same.
 *
 * The companion of {@see RequireTeardownForCreatedResourceRule}, which judges creator calls;
 * both report from {@see UnreleasedResourceFinder}. Register via `rules-optional.neon`.
 *
 * @implements Rule<Class_>
 */
final readonly class RequireTeardownForRawResourceCreationRule implements Rule
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.rawResourceCreation';

    private UnreleasedResourceFinder $finder;

    /**
     * @param list<string> $teardownAttributes   attribute FQCNs that mark a creator, whose arguments and body are not judged here
     * @param list<string> $setupHooks           methods run before the tests, whose creations a teardown hook may release
     * @param list<string> $teardownHooks        methods run after the tests
     * @param list<string> $registrars           functions, or `Class::method` static methods, whose call registers a release
     * @param list<string> $testNamespaceMarkers suffixes of a namespace segment that mark test code
     * @param list<string> $rawTeardownMethods   method names whose call releases raw creation SQL
     */
    public function __construct(
        TestCodeDetector $testCodeDetector,
        array $teardownAttributes = UnreleasedResourceFinder::DEFAULT_TEARDOWN_ATTRIBUTES,
        array $setupHooks = ResourceReleaseDetector::DEFAULT_SETUP_HOOKS,
        array $teardownHooks = UnreleasedResourceFinder::DEFAULT_TEARDOWN_HOOKS,
        array $registrars = UnreleasedResourceFinder::DEFAULT_REGISTRARS,
        array $testNamespaceMarkers = ResourceReleaseDetector::DEFAULT_TEST_NAMESPACE_MARKERS,
        array $rawTeardownMethods = UnreleasedResourceFinder::DEFAULT_RAW_TEARDOWN_METHODS,
    ) {
        $this->finder = new UnreleasedResourceFinder(
            $testCodeDetector,
            $teardownAttributes,
            $setupHooks,
            $teardownHooks,
            $registrars,
            $testNamespaceMarkers,
            $rawTeardownMethods,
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
            static fn (int $line): IdentifierRuleError => RuleErrorBuilder::message(
                'Raw SQL creates a database or schema in test code with no release on every exit, so a failing, '
                . 'throwing or killed run leaves it behind. Wrap the creation in a method marked #[RequiresTeardown], '
                . 'or drop it in a finally that ends after the creation, a shutdown function registered right after '
                . 'it, or tearDown() for a creation in setUp().',
            )->identifier(self::IDENTIFIER)->line($line)->build(),
            $this->finder->unreleasedRawCreationLines($node, $scope->getFile()),
        );
    }
}
