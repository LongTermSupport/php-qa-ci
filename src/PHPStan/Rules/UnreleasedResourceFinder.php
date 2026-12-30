<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * The judgement {@see RequireTeardownForCreatedResourceRule} and
 * {@see RequireTeardownForRawResourceCreationRule} report from: in one class of test code,
 * which creations are not released on every exit.
 *
 * A creation is a call to a creator (a method carrying a teardown attribute, read by
 * {@see TeardownAttributeReader}), or a raw string holding `CREATE DATABASE`/`CREATE SCHEMA`
 * that is not an argument to such a call. {@see ResourceReleaseScanner} reads the facts of
 * each method, {@see ResourceReleaseDetector} decides, by each creation's own line, whether a
 * finally, a registrar or a setup/teardown hook pair releases it. A method that itself
 * carries the attribute is a creator wrapper: what it creates is its caller's to release.
 */
final readonly class UnreleasedResourceFinder
{
    /** @var list<string> */
    public const array DEFAULT_TEARDOWN_ATTRIBUTES = [RequiresTeardown::class];

    /** @var list<string> */
    public const array DEFAULT_TEARDOWN_HOOKS = ['tearDown', 'tearDownAfterClass'];

    /** @var list<string> */
    public const array DEFAULT_REGISTRARS = ['register_shutdown_function'];

    /** @var list<string> */
    public const array DEFAULT_RAW_TEARDOWN_METHODS = ['dropDatabase', 'dropSchema'];

    private TeardownAttributeReader $reader;

    private ResourceReleaseScanner $scanner;

    private ResourceReleaseDetector $detector;

    /**
     * @param list<string> $teardownAttributes   attribute FQCNs that mark a creator
     * @param list<string> $setupHooks           methods run before the tests, whose creations a teardown hook may release
     * @param list<string> $teardownHooks        methods run after the tests
     * @param list<string> $registrars           functions, or `Class::method` static methods, whose call registers a release
     * @param list<string> $testNamespaceMarkers suffixes of a namespace segment that mark test code
     * @param list<string> $rawTeardownMethods   method names whose call releases raw creation SQL
     */
    public function __construct(
        TestCodeDetector $testCodeDetector,
        private array $teardownAttributes = self::DEFAULT_TEARDOWN_ATTRIBUTES,
        array $setupHooks = ResourceReleaseDetector::DEFAULT_SETUP_HOOKS,
        private array $teardownHooks = self::DEFAULT_TEARDOWN_HOOKS,
        private array $registrars = self::DEFAULT_REGISTRARS,
        array $testNamespaceMarkers = ResourceReleaseDetector::DEFAULT_TEST_NAMESPACE_MARKERS,
        private array $rawTeardownMethods = self::DEFAULT_RAW_TEARDOWN_METHODS,
    ) {
        $this->reader   = new TeardownAttributeReader();
        $this->scanner  = new ResourceReleaseScanner();
        $this->detector = new ResourceReleaseDetector($testCodeDetector, $setupHooks, $testNamespaceMarkers);
    }

    /**
     * @return list<array{CreatorCallDto, string}> each unreleased creator call with its teardown method, in source order
     */
    public function unreleasedCreations(Class_ $class, string $filePath): array
    {
        $unreleased = [];
        foreach ($this->judgedMethods($class, $filePath) as $method) {
            $registrarLines = $this->scanner->registrarCallLines($method, ...$this->registrars);
            foreach ($this->creations($method, $class) as [$call, $teardown]) {
                $exitLines   = [...$this->scanner->releasingFinallyEndLines($method, $class, false, $teardown), ...$registrarLines];
                $hookRelease = $this->scanner->hooksRelease($class, $this->teardownHooks, false, $teardown);
                if (!$this->detector->isReleased($call->startLine, $method->name->toString(), $hookRelease, ...$exitLines)) {
                    $unreleased[] = [$call, $teardown];
                }
            }
        }

        return $unreleased;
    }

    /**
     * @return list<int> the line of each unreleased raw creation, in source order
     */
    public function unreleasedRawCreationLines(Class_ $class, string $filePath): array
    {
        $rawRelease = $this->scanner->hooksRelease($class, $this->teardownHooks, true, ...$this->rawTeardownMethods);
        $unreleased = [];
        foreach ($this->judgedMethods($class, $filePath) as $method) {
            $creations = array_column($this->creations($method, $class), 0);
            $exitLines = [
                ...$this->scanner->releasingFinallyEndLines($method, $class, true, ...$this->rawTeardownMethods),
                ...$this->scanner->registrarCallLines($method, ...$this->registrars),
            ];
            foreach ($this->scanner->rawCreationLines($method) as $line) {
                if (array_any($creations, static fn (CreatorCallDto $call): bool => $call->spans($line))) {
                    continue;
                }

                if (!$this->detector->isReleased($line, $method->name->toString(), $rawRelease, ...$exitLines)) {
                    $unreleased[] = $line;
                }
            }
        }

        return $unreleased;
    }

    /**
     * @return list<ClassMethod> the class's methods when it is test code, creator wrappers excluded
     */
    private function judgedMethods(Class_ $class, string $filePath): array
    {
        $className = $class->namespacedName?->toString();
        if (null === $className || !$this->detector->isJudged($filePath, $className)) {
            return [];
        }

        return array_values(array_filter(
            $class->getMethods(),
            fn (ClassMethod $method): bool => !$this->scanner->carriesAttribute($method, ...$this->teardownAttributes),
        ));
    }

    /**
     * @return list<array{CreatorCallDto, string}> the method's calls to a creator, with its teardown method
     */
    private function creations(ClassMethod $method, Class_ $class): array
    {
        $creations = [];
        foreach ($this->scanner->creatorCalls($method, $class) as $call) {
            $teardown = $this->reader->teardownFor($call->className, $call->methodName, ...$this->teardownAttributes);
            if (null !== $teardown) {
                $creations[] = [$call, $teardown];
            }
        }

        return $creations;
    }
}
