<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

/**
 * Pure, framework-free decisions of {@see RequireTeardownForCreatedResourceRule}, kept out
 * of the rule so they are unit-tested without PHPStan's Scope.
 *
 * Which code is judged: test code only, meaning a file under the project's own tests/
 * ({@see TestCodeDetector}, anchored on the project root) or a class one of whose namespace
 * segments ends with a configured marker (`Tests` by default).
 *
 * Whether one creation is released, judged by its own source line:
 *   - an exit at or after the creation's line releases it: the last line of a finally that
 *     calls the teardown, or the line of a registrar call. One before the creation covers
 *     nothing, since it cannot hold what does not yet exist;
 *   - otherwise a creation in a setup hook is released when a teardown hook of the class
 *     calls the teardown. A class teardown hook covers no creation in any other method.
 */
final readonly class ResourceReleaseDetector
{
    /** @var list<string> */
    public const array DEFAULT_SETUP_HOOKS = ['setUp', 'setUpBeforeClass'];

    /** @var list<string> */
    public const array DEFAULT_TEST_NAMESPACE_MARKERS = ['Tests'];

    /**
     * @param list<string> $setupHooks           methods a test framework runs before the tests
     * @param list<string> $testNamespaceMarkers suffixes of a namespace segment that mark test code
     */
    public function __construct(
        private TestCodeDetector $testCodeDetector,
        private array $setupHooks = self::DEFAULT_SETUP_HOOKS,
        private array $testNamespaceMarkers = self::DEFAULT_TEST_NAMESPACE_MARKERS,
    ) {
    }

    public function isJudged(string $filePath, string $className): bool
    {
        if ($this->testCodeDetector->isTestCode($filePath, null)) {
            return true;
        }

        return array_any(
            explode('\\', $className),
            fn (string $segment): bool => array_any(
                $this->testNamespaceMarkers,
                static fn (string $marker): bool => '' !== $marker && str_ends_with($segment, $marker),
            ),
        );
    }

    /**
     * @param int    $creationLine         the line the creation starts on
     * @param string $enclosingMethod      the method the creation is in
     * @param bool   $teardownHookReleases whether a teardown hook of the class releases it
     * @param int    ...$exitLines         lines of the method's exits: a releasing finally's last line, a registrar call
     */
    public function isReleased(int $creationLine, string $enclosingMethod, bool $teardownHookReleases, int ...$exitLines): bool
    {
        if (array_any($exitLines, static fn (int $exitLine): bool => $exitLine >= $creationLine)) {
            return true;
        }

        return $teardownHookReleases && $this->isSetupHook($enclosingMethod);
    }

    private function isSetupHook(string $methodName): bool
    {
        return array_any(
            $this->setupHooks,
            static fn (string $hook): bool => 0 === strcasecmp($hook, $methodName),
        );
    }
}
