<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Arkitect;

use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;

/**
 * Proves the bundled PHPArkitect phar enforces architecture rules end-to-end:
 * a project that satisfies its rules exits 0, one that violates them exits 1
 * and names the offending class. This guards the tool integration (phar
 * present + runnable, config API stable, exit-code contract) that
 * PhpArkitectTool relies on.
 *
 * @internal
 */
#[Large]
#[CoversNothing]
final class ArkitectCheckTest extends TestCase
{
    private const string PHAR = __DIR__ . '/../../../vendor-phar/phparkitect.phar';

    private const string ASSETS = __DIR__ . '/../../assets/arkitect';

    private const string DEFAULT_RULES = __DIR__ . '/../../../configDefaults/generic/phparkitect-rules-default.php';

    private const string NO_VIOLATIONS = 'No violations detected';

    private const string ENTRY_CONFIG = __DIR__ . '/../../../configDefaults/generic/phparkitect.php';

    private const string CLASS_SET = __DIR__ . '/../../../configDefaults/generic/phparkitect-class-set.php';

    private const string AUTOLOAD = '/autoload.php';

    private const string IGNORED_PATHS_FIXTURE = '/projectIgnoredPaths';

    private const string SRC = '/src';

    public function testValidProjectPasses(): void
    {
        [$exitCode, $output] = $this->runCheck(self::ASSETS . '/projectValid');

        self::assertSame(0, $exitCode, "Expected no violations, got:\n" . $output);
        self::assertStringContainsString(self::NO_VIOLATIONS, $output);
    }

    public function testInvalidProjectFailsAndNamesViolation(): void
    {
        [$exitCode, $output] = $this->runCheck(self::ASSETS . '/projectInvalid');

        self::assertSame(1, $exitCode, "Expected a violation, got:\n" . $output);
        // The line by which the lane tells a finished check from one that gave up.
        self::assertStringContainsString('violations detected!', $output);
        // The offending class violates the *Controller naming rule.
        self::assertStringContainsString('Home', $output);
        self::assertStringContainsString('should have a name that matches', $output);
    }

    /**
     * A project that EXTENDS the shipped default rule set inherits the house
     * naming conventions: an interface not suffixed *Interface is rejected,
     * proving PHPQACI_ARKITECT_RULES_DEFAULT wiring works end-to-end.
     */
    public function testShippedDefaultRulesAreEnforcedWhenExtended(): void
    {
        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectExtendsDefaults',
            ['PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES],
        );

        self::assertSame(1, $exitCode, "Expected a default-rule violation, got:\n" . $output);
        self::assertStringContainsString('Repository', $output);
        self::assertStringContainsString('*Interface', $output);
    }

    /**
     * A project that OPTS IN to the stricter optional tier inherits its rules:
     * an abstract class not prefixed Abstract* is rejected. Proves the
     * PHPQACI_ARKITECT_RULES_OPTIONAL wiring works end-to-end.
     */
    public function testOptionalTierIsEnforcedWhenOptedIn(): void
    {
        $optionalRules = __DIR__ . '/../../../configDefaults/generic/phparkitect-rules-optional.php';

        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectOptional',
            ['PHPQACI_ARKITECT_RULES_OPTIONAL' => $optionalRules],
        );

        self::assertSame(1, $exitCode, "Expected an optional-tier violation, got:\n" . $output);
        self::assertStringContainsString('Base', $output);
        self::assertStringContainsString('Abstract*', $output);
    }

    /**
     * The migrated Throwable->*Exception convention (formerly accountsiq's
     * deleted ExceptionSuffixRule, now solely the optional tier's IsA rule) must
     * reject a \Throwable whose name does not end Exception — and must NOT flag a
     * correctly-suffixed one. This is the only behavioural coverage of that rule.
     */
    public function testOptionalTierEnforcesExceptionSuffix(): void
    {
        $optionalRules = __DIR__ . '/../../../configDefaults/generic/phparkitect-rules-optional.php';

        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectOptionalException',
            ['PHPQACI_ARKITECT_RULES_OPTIONAL' => $optionalRules],
        );

        self::assertSame(1, $exitCode, "Expected an Exception-suffix violation, got:\n" . $output);
        self::assertStringContainsString('BadError', $output);
        self::assertStringContainsString('*Exception', $output);
        // The correctly-suffixed Throwable must not be reported (no false positive).
        self::assertStringNotContainsString('ValidPaymentException', $output);
    }

    /**
     * The default tier ships three node-kind rules (Interface/Enum/Trait). Beyond
     * the interface case above, prove the Enum and Trait suffix rules also fire —
     * all three were migrated from the deleted PHPStan RequireTypeSuffixRule.
     */
    public function testDefaultTierEnforcesEnumAndTraitSuffixes(): void
    {
        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectExtendsDefaults',
            ['PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES],
        );

        self::assertSame(1, $exitCode, "Expected enum/trait violations, got:\n" . $output);
        self::assertStringContainsString('Status', $output);
        self::assertStringContainsString('*Enum', $output);
        self::assertStringContainsString('Helper', $output);
        self::assertStringContainsString('*Trait', $output);
    }

    /**
     * The default tier's DTO convention, valid half: a *Dto that is final,
     * readonly and inside a Dto namespace passes. The fixture also holds a
     * ShapeDtoInterface in that same Dto namespace — arkitect ignores an
     * expression's appliesTo() inside should(), so this pins the explicit
     * andThat(IsNot*) kind carve-out. Drop those guards and this test goes red.
     */
    public function testDefaultTierAcceptsAConformingDto(): void
    {
        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectDtoValid',
            ['PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES],
        );

        self::assertSame(0, $exitCode, "Expected a conforming Dto to pass, got:\n" . $output);
        self::assertStringContainsString(self::NO_VIOLATIONS, $output);
    }

    /**
     * The default tier's DTO convention, invalid half. Each of the three ways to
     * break it is a separate fixture class, so a rule silently dropped from the
     * tier fails this test rather than hiding behind its neighbours: Foo lacks
     * the suffix, BazDto sits outside a Dto namespace, and QuxDto is neither
     * final nor readonly.
     */
    public function testDefaultTierEnforcesTheDtoConvention(): void
    {
        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/projectDtoInvalid',
            ['PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES],
        );

        self::assertSame(1, $exitCode, "Expected Dto violations, got:\n" . $output);
        // Each expectation names the fixture class INSIDE arkitect's report line
        // ("<FQCN> has N violations"). The trailing prose is load-bearing twice
        // over: it pins the violation COUNT per class, and it keeps the literal
        // from being a bare class name — which Rector would rewrite to ::class,
        // producing a reference to a fixture that is deliberately not
        // autoloadable and a PHPStan class.notFound.
        // Missing *Dto suffix inside a Dto namespace.
        self::assertStringContainsString('ArkitectFixture\Dto\Foo has 1 violations', $output);
        self::assertStringContainsString('*Dto', $output);
        // Correctly suffixed but stranded outside a Dto namespace.
        self::assertStringContainsString('ArkitectFixture\Bar\BazDto has 1 violations', $output);
        self::assertStringContainsString('should reside in one of these namespaces', $output);
        // Correctly named and placed, but mutable — one violation per rule.
        self::assertStringContainsString('QuxDto should be final', $output);
        self::assertStringContainsString('QuxDto should be readonly', $output);
    }

    /**
     * The production zero-config path: a project with NO qaConfig/phparkitect.php
     * still gets the default tier applied to its srcDir via the shipped entry
     * config, driven by PHPQACI_ARKITECT_SRC_DIR + PHPQACI_ARKITECT_RULES_DEFAULT.
     * Every other test uses a per-fixture config; this exercises the most-used
     * real path (the shipped configDefaults/generic/phparkitect.php).
     */
    public function testZeroConfigDefaultEntryAppliesDefaultTier(): void
    {
        $entryConfig = self::ENTRY_CONFIG;

        [$exitCode, $output] = $this->runCheckConfig(
            $entryConfig,
            self::ASSETS . '/projectExtendsDefaults/autoload.php',
            [
                'PHPQACI_ARKITECT_SRC_DIR'       => self::ASSETS . '/projectExtendsDefaults/src',
                'PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES,
            ],
        );

        self::assertSame(1, $exitCode, "Expected the shipped entry config to enforce the default tier, got:\n" . $output);
        self::assertStringContainsString('*Interface', $output);
    }

    /**
     * withIgnoredPaths() through the shipped entry config: the class set drops
     * src/Legacy, anchored at the source dir, and keeps src/Domain/Legacy.
     */
    public function testAnIgnoredPathIsDroppedOnlyWhereItIsAnchored(): void
    {
        $project = self::ASSETS . self::IGNORED_PATHS_FIXTURE;

        $this->assertLegacyIsDroppedAndTheDeeperLegacyKept($project . self::SRC, $project, null, '');
    }

    /**
     * The project template hands the factory `__DIR__ . '/../src'`, and Finder
     * keeps the `..` in every pathname it yields, so the class set must compare
     * folded paths or the ignored path is never matched.
     */
    public function testAnIgnoredPathIsDroppedWhenTheSourceDirIsNotCanonical(): void
    {
        $project = self::ASSETS . self::IGNORED_PATHS_FIXTURE;

        $this->assertLegacyIsDroppedAndTheDeeperLegacyKept($project . '/src/../src', \Safe\realpath($project), null, ' through a non-canonical source dir');
    }

    /**
     * A relative source dir is resolved against the working directory, the
     * same base the ignored paths were made absolute from, so it drops them
     * too.
     */
    public function testAnIgnoredPathIsDroppedWhenTheSourceDirIsRelative(): void
    {
        $project = \Safe\realpath(self::ASSETS . self::IGNORED_PATHS_FIXTURE);

        $this->assertLegacyIsDroppedAndTheDeeperLegacyKept('src', $project, $project, ' through a relative source dir');
    }

    /**
     * Finder follows a symlinked directory and yields its files under the
     * link's own name, so an ignored path that is a symlink is matched by that
     * name, never by where it points.
     */
    public function testAnIgnoredSymlinkedDirectoryIsDropped(): void
    {
        $project = TempDir::create('phpqaci-ark-symlink');

        try {
            $project->write('autoload.php', "<?php\n\ndeclare(strict_types=1);\n");
            $project->write('src/Domain/Gateway.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace ArkitectFixture\\Domain;\n\ninterface Gateway\n{\n}\n");
            $project->write('ext/Linked.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace ArkitectFixture\\Linked;\n\ninterface Linked\n{\n}\n");
            \Safe\symlink('../ext', $project->path . '/src/Linked');

            [$exitCode, $output] = $this->runCheckConfig(
                self::ENTRY_CONFIG,
                $project->path . self::AUTOLOAD,
                [
                    'PHPQACI_ARKITECT_SRC_DIR'       => $project->path . self::SRC,
                    'PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES,
                    'PHPQACI_ARKITECT_CLASS_SET'     => self::CLASS_SET,
                    'PHPQACI_ARKITECT_IGNORED_PATHS' => $project->path . '/src/Linked',
                ],
            );
        } finally {
            $project->remove();
        }

        self::assertSame(1, $exitCode, "Expected the Domain interface to be reported, got:\n" . $output);
        self::assertStringContainsString('ArkitectFixture\Domain\Gateway has 1 violations', $output);
        self::assertStringNotContainsString('ArkitectFixture\Linked\Linked has', $output, 'a class under an ignored symlinked directory reached arkitect');
    }

    /**
     * Generated code is a directory named Generated. A class or a directory
     * that only has the word in its name is the project's own code.
     */
    public function testOnlyADirectoryNamedGeneratedIsLeftOut(): void
    {
        $project = TempDir::create('phpqaci-ark-generated');

        try {
            $project->write('autoload.php', "<?php\n\ndeclare(strict_types=1);\n");
            foreach (['Generated/Client', 'Event/InvoiceGeneratedEvent', 'PreGenerated/Draft'] as $path) {
                $project->write('src/' . $path . '.php', \sprintf(
                    "<?php\n\ndeclare(strict_types=1);\n\nnamespace ArkitectFixture\\%s;\n\ninterface %s\n{\n}\n",
                    str_replace('/', '\\', \dirname($path)),
                    basename($path),
                ));
            }

            [$exitCode, $output] = $this->runCheckConfig(
                self::ENTRY_CONFIG,
                $project->path . self::AUTOLOAD,
                [
                    'PHPQACI_ARKITECT_SRC_DIR'       => $project->path . self::SRC,
                    'PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES,
                    'PHPQACI_ARKITECT_CLASS_SET'     => self::CLASS_SET,
                ],
            );
        } finally {
            $project->remove();
        }

        self::assertSame(1, $exitCode, "Expected the two interfaces to be reported, got:\n" . $output);
        self::assertStringContainsString('ArkitectFixture\Event\InvoiceGeneratedEvent has 1 violations', $output);
        self::assertStringContainsString('ArkitectFixture\PreGenerated\Draft has 1 violations', $output);
        self::assertStringNotContainsString('ArkitectFixture\Generated\Client has', $output);
    }

    /**
     * The shipped consumer API-boundary factory: a consumer that reaches the
     * library only through its public @api namespace passes. Proves the
     * PHPQACI_ARKITECT_CONSUMER_API_BOUNDARY factory wiring works end-to-end and
     * does not over-fire on legitimate facade-only usage.
     */
    public function testConsumerApiBoundaryAllowsPublicNamespaceOnly(): void
    {
        $factory = __DIR__ . '/../../../configDefaults/generic/phparkitect-consumer-api-boundary.php';

        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/consumerBoundaryValid',
            ['PHPQACI_ARKITECT_CONSUMER_API_BOUNDARY' => $factory],
        );

        self::assertSame(0, $exitCode, "Expected facade-only usage to pass, got:\n" . $output);
        self::assertStringContainsString(self::NO_VIOLATIONS, $output);
    }

    /**
     * The same factory rejects a consumer that depends on an internal namespace
     * of the library, naming the offending class and explaining why.
     */
    public function testConsumerApiBoundaryRejectsInternalDependency(): void
    {
        $factory = __DIR__ . '/../../../configDefaults/generic/phparkitect-consumer-api-boundary.php';

        [$exitCode, $output] = $this->runCheck(
            self::ASSETS . '/consumerBoundaryInvalid',
            ['PHPQACI_ARKITECT_CONSUMER_API_BOUNDARY' => $factory],
        );

        self::assertSame(1, $exitCode, "Expected an internal-dependency violation, got:\n" . $output);
        self::assertStringContainsString('BadService', $output);
        self::assertStringContainsString('Acme\Widget\Internal', $output);
    }

    /**
     * Runs the shipped entry config over the projectIgnoredPaths fixture with
     * src/Legacy ignored. Both fixture interfaces break the default *Interface
     * rule, so the one reported is the one the class set handed to arkitect.
     *
     * @param string      $ignoredRoot the project root the ignored path is built from
     * @param string|null $cwd         the working directory arkitect runs in
     * @param string      $how         how the ignored class would have got through, for the failure message
     */
    private function assertLegacyIsDroppedAndTheDeeperLegacyKept(string $srcDir, string $ignoredRoot, ?string $cwd, string $how): void
    {
        $project = self::ASSETS . self::IGNORED_PATHS_FIXTURE;

        [$exitCode, $output] = $this->runCheckConfig(
            self::ENTRY_CONFIG,
            $project . self::AUTOLOAD,
            [
                'PHPQACI_ARKITECT_SRC_DIR'       => $srcDir,
                'PHPQACI_ARKITECT_RULES_DEFAULT' => self::DEFAULT_RULES,
                'PHPQACI_ARKITECT_CLASS_SET'     => self::CLASS_SET,
                'PHPQACI_ARKITECT_IGNORED_PATHS' => $ignoredRoot . '/src/Legacy',
            ],
            $cwd,
        );

        self::assertSame(1, $exitCode, "Expected the deeper Legacy interface to be reported, got:\n" . $output);
        self::assertStringContainsString('ArkitectFixture\Domain\Legacy\Gateway has 1 violations', $output);
        self::assertStringNotContainsString('ArkitectFixture\Legacy\Repository has', $output, 'a class under the ignored path reached arkitect' . $how);
    }

    /**
     * @param array<string, string> $env extra environment for the phar process
     *
     * @return array{0: int, 1: string}
     */
    private function runCheck(string $projectDir, array $env = []): array
    {
        return $this->runCheckConfig($projectDir . '/phparkitect.php', $projectDir . self::AUTOLOAD, $env);
    }

    /**
     * @param array<string, string> $env extra environment for the phar process
     *
     * @return array{0: int, 1: string}
     */
    private function runCheckConfig(string $configPath, string $autoloadPath, array $env = [], ?string $cwd = null): array
    {
        $envPrefix = null === $cwd ? '' : 'cd ' . escapeshellarg($cwd) . ' && ';
        foreach ($env as $name => $value) {
            $envPrefix .= $name . '=' . escapeshellarg($value) . ' ';
        }

        $cmd = $envPrefix . \sprintf(
            '%s -f %s -- check --config=%s --autoload=%s --no-interaction --no-ansi 2>&1',
            escapeshellarg(\PHP_BINARY),
            escapeshellarg(self::PHAR),
            escapeshellarg($configPath),
            escapeshellarg($autoloadPath),
        );

        $output   = [];
        $exitCode = 0;
        // \Safe\exec's by-ref params are typed loosely by the stubs ($output as
        // untyped array, $exitCode nullable); it throws on failure, so on return
        // they are populated. Rebuild a string output with a type-safe guard
        // (exec lines are always strings) for a clean array{int, string} return.
        \Safe\exec($cmd, $output, $exitCode);

        $text = '';
        foreach ($output ?? [] as $line) {
            if (\is_string($line)) {
                $text .= $line . "\n";
            }
        }

        return [$exitCode ?? 1, $text];
    }
}
