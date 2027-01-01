<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan;

use LTS\PHPQA\PHPStan\ActiveRulesLister;
use LTS\PHPQA\PHPStan\Dto\ActiveRuleEntryDto;
use LTS\PHPQA\Pipeline\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Defence for the class "a project's active defences can only be learned by
 * violating them one at a time". ActiveRulesLister must derive its listing
 * from the resolved PHPStan configuration — following includes, collecting
 * both `rules:` classes and `phpstan.rules.rule`-tagged services, resolving
 * identifiers via RuleDocResolver where a rule declares one — and must also
 * enumerate the project record (ignoreErrors) with any preceding comment
 * recovered as justification.
 *
 * @internal
 */
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Turbo\TurboFreshness::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(ActiveRulesLister::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Dto\ActiveDefencesListingDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ActiveRuleEntryDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Dto\PipelineLaneDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Dto\ProjectRecordEntryDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Dto\RuleDocEntryDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\RuleDocResolver::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\ProjectRecord\NeonIncludeChain::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\InstalledPhpstanExtensions::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\ProjectRecord\Dto\NeonIncludeChainDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\ProjectRecord\Dto\NeonRecordFileDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\InfectionConfig\InfectionConfigSourceDirectoriesCheck::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\ProjectRecord\IgnoreErrorsJustificationCheck::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PackageType\ExplicitPackageTypeCheck::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\BranchNamePolicyTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitHubEvent::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecksTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecks\ComposerGlobalConfig::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerRequireCheckerTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ConfigTemplateIgnoreListTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\InfectionConfigSourceDirsTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\InfectionDiffFilter::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\InfectionTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\MarkdownLinksTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\DocsProseTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\DocumentedQaCommandsTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\OpcacheTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PackageTypeTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\DeadCodeTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\DependencyFreshnessTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpArkitectTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpCsFixerTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpLintTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpStrictTypesTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpstanIgnoreJustificationTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpstanTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\Phpstan\DiagnoseTurboProbe::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpunitTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\Psr4ValidateTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\RectorTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\SensitiveParameterUsageTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ShellCheckTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ActionsQaTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\AnalysedPathsTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ChangelogTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\TwigLintTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerDependencyAnalyserTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpcpdTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\TwigCsFixerTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\MarkdownFormatTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\HooksDaemon\HooksDaemonCliLocator::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\VersionPinsTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\YamlLintTool::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolDefinitionDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\ShippedTools::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ToolRegistry::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\PhaseDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\PhaseEnum::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\ActiveArkitectRules::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Arkitect\ArkitectRuleDump::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\PlatformDetector::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\ProjectQaConfigReader::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Lane\PhpArkitect\ArkitectEnvironment::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\ProcessTree::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\RunningProcesses::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Process\SymfonyProcessRunner::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Config\PipelineConfigLoader::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\PipelineBuilder::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\PipelineDefinitionDto::class)]
#[\PHPUnit\Framework\Attributes\Small]
final class ActiveRulesListerTest extends TestCase
{
    private const string QA_CI_ROOT = __DIR__ . '/../../..';

    private const string FIXTURE_PROJECT = __DIR__ . '/../../assets/ActiveRulesLister/projectFixture';

    private const string LEGACY_IGNORED_IDENTIFIER = 'class.notFound';

    private const string PROJECT_NEON = 'qaConfig/phpstan.neon';

    private const string NO_RULES = "rules: []\n";

    public function testAProjectsOwnRulesAreListedFromItsOwnIndex(): void
    {
        $project = self::QA_CI_ROOT . '/tests/assets/ActiveRulesLister/ownIndexProject';
        $rules   = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project)->rules;
        $own     = array_values(array_filter($rules, static fn (ActiveRuleEntryDto $rule): bool => null === $rule->package));

        self::assertSame(
            ['acme.indexed', 'acme.builder'],
            array_map(static fn (ActiveRuleEntryDto $rule): ?string => $rule->identifier, $own),
        );
        self::assertSame(
            ['No indexed thing', 'No built thing'],
            array_map(static fn (ActiveRuleEntryDto $rule): ?string => $rule->summary, $own),
        );
        self::assertSame(\Safe\realpath($project . '/rules-docs/indexed.md'), $own[0]->docPath);
    }

    public function testTextOutputListsRulesLanesAndProjectRecordExactly(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $lister->list(self::FIXTURE_PROJECT);

        self::assertSame(self::FIXTURE_PROJECT . '/qaConfig/phpstan.neon', $listing->configPath);

        self::assertCount(2, $listing->rules);

        $withIdentifier = $listing->rules[0];
        self::assertSame(\LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::IDENTIFIER, $withIdentifier->identifier);
        self::assertSame(\LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::class, $withIdentifier->ruleClass);
        self::assertSame('No exec/eval/unserialize and similar', $withIdentifier->summary);
        self::assertSame(
            \Safe\realpath(self::QA_CI_ROOT . '/docs/phpstan-rules/forbid-dangerous-functions.md'),
            $withIdentifier->docPath,
        );

        $withoutIdentifier = $listing->rules[1];
        self::assertNull($withoutIdentifier->identifier);
        self::assertSame(
            \LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule::class,
            $withoutIdentifier->ruleClass,
        );
        self::assertNull($withoutIdentifier->summary);
        self::assertNull($withoutIdentifier->docPath);

        self::assertNotEmpty($listing->pipelineLanes);
        $laneNames = array_map(static fn (\LTS\PHPQA\PHPStan\Dto\PipelineLaneDto $lane): string => $lane->name, $listing->pipelineLanes);
        self::assertContains('branchNamePolicy', $laneNames);
        self::assertContains('sensitiveParameterUsage', $laneNames);
        self::assertContains('packageType', $laneNames);
        self::assertContains('phpArkitect', $laneNames);
        self::assertContains('psr4Validate', $laneNames);
        self::assertContains('phpStrictTypes', $laneNames);
        self::assertContains('composerRequireChecker', $laneNames);
        self::assertContains('markdownLinks', $laneNames);
        self::assertContains('rector', $laneNames);
        self::assertContains('phpCsFixer', $laneNames);
        self::assertContains('phpunit', $laneNames);
        self::assertContains('infection', $laneNames);
        self::assertNotContains('phpstan', $laneNames);

        $lanesByName = [];
        foreach ($listing->pipelineLanes as $lane) {
            $lanesByName[$lane->name] = $lane;
        }

        self::assertSame('linting', $lanesByName['psr4Validate']->phase);
        self::assertSame('staticAnalysis', $lanesByName['phpArkitect']->phase);
        self::assertSame('testing', $lanesByName['phpunit']->phase);
        self::assertNull($lanesByName['uniterate']->phase);

        self::assertSame('useInfection', $lanesByName['infection']->optInVariable);
        self::assertSame('useArkitect', $lanesByName['phpArkitect']->optInVariable);
        self::assertNull($lanesByName['psr4Validate']->optInVariable);

        self::assertCount(1, $listing->projectRecord);
        $record = $listing->projectRecord[0];
        self::assertSame(self::LEGACY_IGNORED_IDENTIFIER, $record->identifier);
        self::assertSame('some/legacy/path.php', $record->path);
        self::assertSame(2, $record->count);
        self::assertSame(
            'Justification: legacy generated code, tracked for removal in TICKET-123.',
            $record->justification,
        );

        $text = $lister->renderText($listing);
        self::assertStringContainsString(\LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::IDENTIFIER, $text);
        self::assertStringContainsString('No exec/eval/unserialize and similar', $text);
        self::assertStringContainsString('FixtureProjectRule', $text);
        self::assertStringContainsString('not declared', $text);
        self::assertStringContainsString('Pipeline lanes', $text);
        self::assertStringContainsString('branchNamePolicy', $text);
        self::assertStringContainsString('Project record', $text);
        self::assertStringContainsString(self::LEGACY_IGNORED_IDENTIFIER, $text);
        self::assertStringContainsString(
            'Justification: legacy generated code, tracked for removal in TICKET-123.',
            $text,
        );
    }

    /**
     * A check the run itself performs has no lane to be listed under, and is still a defence a reader
     * must be able to find, and from the name to its page.
     */
    public function testACheckOfTheRunItselfIsListedWithItsIdentifierAndPage(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $lister->list(self::FIXTURE_PROJECT);

        $found = array_values(array_filter(
            $listing->pipelineLanes,
            static fn (\LTS\PHPQA\PHPStan\Dto\PipelineLaneDto $lane): bool => \LTS\PHPQA\Pipeline\Runner\TrackedTreeWatch::IDENTIFIER === $lane->identifier,
        ));

        self::assertCount(1, $found);
        self::assertSame('trackedFilesUnchanged', $found[0]->name);
        self::assertNull($found[0]->phase);
        self::assertSame(
            \Safe\realpath(self::QA_CI_ROOT . '/docs/tools/trackedFilesUnchanged.md'),
            $found[0]->docPath,
        );
    }

    /**
     * Toolchain specification 5.1: being able to name a defence is only half of it —
     * a reader who finds a lane in the listing must be able to get from there to the
     * page that states the correct construction. The listing carried name, identifier,
     * summary and phase, so a lane could be named but not read about.
     */
    public function testEveryListedLaneOffersADocumentationRoute(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $lister->list(self::FIXTURE_PROJECT);

        $lanesByName = [];
        foreach ($listing->pipelineLanes as $lane) {
            $lanesByName[$lane->name] = $lane;
        }

        self::assertSame(
            \Safe\realpath(self::QA_CI_ROOT . '/docs/tools/markdownLinks.md'),
            $lanesByName['markdownLinks']->docPath,
            'a lane with a remediation page must resolve to it',
        );
        self::assertSame(
            \Safe\realpath(self::QA_CI_ROOT . '/docs/tools/docsProse.md'),
            $lanesByName['docsProse']->docPath,
        );

        // A phase runner is not a defence and documents nothing of its own.
        self::assertNull($lanesByName['allLintingTools']->docPath);

        $text = $lister->renderText($listing);
        self::assertStringContainsString('docs/tools/markdownLinks.md', $text, 'the text listing must print the route');
        self::assertStringContainsString('phpqaci.markdownLinks', $text, 'the text listing must print the identifier');
    }

    /**
     * Toolchain specification 8.1: every identifier php-qa-ci can print must reach a
     * page stating the correct construction. A lane that names itself on failure and
     * then resolves to nothing leaves the reader exactly where they started.
     *
     * This is the defence for the class "an index row whose documentation link does not
     * resolve, silently". It is silent by construction: the row is present and looks
     * right, `bin/rule-doc` still prints the summary, and nothing anywhere fails — so
     * only an assertion over the resolved path can see it.
     */
    public function testEveryLaneWithAnIdentifierResolvesToAnExistingPage(): void
    {
        $listing = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list(self::FIXTURE_PROJECT);

        $unresolved = [];
        foreach ($listing->pipelineLanes as $lane) {
            if (null === $lane->identifier) {
                continue;
            }

            if (null === $lane->docPath || !is_file($lane->docPath)) {
                $unresolved[] = \sprintf('%s (%s)', $lane->name, $lane->identifier);
            }
        }

        self::assertSame([], $unresolved, \sprintf(
            "every lane that can print an identifier must resolve to a page; these do not:\n  %s",
            implode("\n  ", $unresolved),
        ));
    }

    public function testJsonOutputIsValidAndStructured(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $lister->list(self::FIXTURE_PROJECT);

        $json    = $lister->renderJson($listing);
        $decoded = \Safe\json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertSame(self::FIXTURE_PROJECT . '/qaConfig/phpstan.neon', $decoded['configPath']);

        $rules = $decoded['rules'];
        self::assertIsArray($rules);
        self::assertCount(2, $rules);
        $firstRule = $rules[0];
        self::assertIsArray($firstRule);
        self::assertSame(\LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::IDENTIFIER, $firstRule['identifier']);
        $secondRule = $rules[1];
        self::assertIsArray($secondRule);
        self::assertNull($secondRule['identifier']);

        $projectRecord = $decoded['projectRecord'];
        self::assertIsArray($projectRecord);
        self::assertCount(1, $projectRecord);
        $firstRecord = $projectRecord[0];
        self::assertIsArray($firstRecord);
        self::assertSame(self::LEGACY_IGNORED_IDENTIFIER, $firstRecord['identifier']);

        self::assertNotEmpty($decoded['pipelineLanes']);

        self::assertSame(['configPath', 'rules', 'arkitect', 'pipelineLanes', 'projectRecord'], array_keys($decoded));
    }

    public function testProjectWithNoQaConfigFallsBackToTheShippedDefault(): void
    {
        $lister  = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing = $lister->list(sys_get_temp_dir());

        self::assertSame(
            self::QA_CI_ROOT . '/configDefaults/generic/phpstan.neon',
            $listing->configPath,
        );
        self::assertSame([], $listing->rules);
        self::assertSame([], $listing->projectRecord);
    }

    /**
     * The listing walks includes with the same NeonIncludeChain the justification lane
     * uses: a cycle is read once rather than recursing until the stack runs out, and
     * PHPStan's own %rootDir% configuration is not a project file to open.
     */
    public function testACyclicIncludeAndPhpstansOwnConfigurationAreWalkedOnce(): void
    {
        $listing = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list(__DIR__ . '/../../assets/ActiveRulesLister/cyclicProject');

        self::assertSame(
            [\LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::class, \LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule::class],
            array_map(static fn (ActiveRuleEntryDto $rule): string => $rule->ruleClass, $listing->rules),
        );
    }

    /**
     * In a consuming project the bundled tiers arrive through phpstan/extension-installer,
     * not through an include in its phpstan.neon. A listing that read only the neon tree
     * listed none of them there. A file reached both ways is read once.
     */
    public function testRulesTheExtensionInstallerDeliversAreListedWithTheirPackage(): void
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-installer');

        try {
            $project->write('vendor/acme/rules/rules.neon', "rules:\n    - LTS\\PHPQA\\PHPStan\\Rules\\ForbidDangerousFunctionsRule\n    - Acme\\Rules\\NoIdentifierRule\n");
            $project->write(self::PROJECT_NEON, "includes:\n    - ../vendor/acme/rules/rules.neon\n\nrules:\n    - LTS\\PHPQA\\Tests\\Assets\\ActiveRulesLister\\FixtureProjectRule\n");
            $project->write(
                'vendor/phpstan/extension-installer/src/GeneratedConfig.php',
                "<?php\nnamespace PHPStan\\ExtensionInstaller;\nfinal class GeneratedConfig\n{\n    public const EXTENSIONS = ['acme/rules' => ['relative_install_path' => '../../../acme/rules', 'extra' => ['includes' => ['rules.neon', 'more.neon']]]];\n}\n",
            );
            $project->write('vendor/acme/rules/more.neon', "conditionalTags:\n    Acme\\Rules\\OtherRule:\n        phpstan.rules.rule: %acme.otherRule%\n    Acme\\Rules\\NotARule:\n        phpstan.broker.dynamicMethodReturnTypeExtension: true\n");

            $listing = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project->path);
        } finally {
            $project->remove();
        }

        self::assertSame(
            [
                \LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule::class . ' ',
                'Acme\Rules\NoIdentifierRule ',
                \LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule::class . ' ',
                'Acme\Rules\OtherRule acme/rules',
            ],
            array_map(static fn (ActiveRuleEntryDto $rule): string => $rule->ruleClass . ' ' . $rule->package, $listing->rules),
        );
    }

    /**
     * PHPStan's documented `phar://phpstan.phar/conf/bleedingEdge.neon` include is
     * PHPStan's own configuration, so the listing (and the agent summary written from
     * it) reads the project's rules past it rather than failing.
     */
    public function testPhpstansOwnConfigurationInsideItsPharIsNotAProjectFile(): void
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-phar');

        try {
            $project->write(self::PROJECT_NEON, "includes:\n    - phar://phpstan.phar/conf/bleedingEdge.neon\n\nrules:\n    - LTS\\PHPQA\\Tests\\Assets\\ActiveRulesLister\\FixtureProjectRule\n");

            $listing = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project->path);
        } finally {
            $project->remove();
        }

        self::assertSame(
            [\LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule::class],
            array_map(static fn (ActiveRuleEntryDto $rule): string => $rule->ruleClass, $listing->rules),
        );
    }

    /** Nette's `!` replaces rather than merges a key; PHPStan applies it all the same. */
    public function testKeysWrittenWithTheMergeOverrideMarkAreListed(): void
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-bang');

        try {
            $project->write(self::PROJECT_NEON, <<<'NEON'
                rules!:
                    - LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule

                services!:
                    -
                        class!: LTS\PHPQA\Tests\Assets\ActiveRulesLister\TaggedServiceRule
                        tags!:
                            - phpstan.rules.rule

                parameters!:
                    ignoreErrors!:
                        # recorded reason
                        - identifier: missingType.return
                NEON);

            $listing = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project->path);
        } finally {
            $project->remove();
        }

        self::assertContains(
            \LTS\PHPQA\Tests\Assets\ActiveRulesLister\FixtureProjectRule::class,
            array_map(static fn (ActiveRuleEntryDto $rule): string => $rule->ruleClass, $listing->rules),
        );
        self::assertContains(
            'LTS\PHPQA\Tests\Assets\ActiveRulesLister\TaggedServiceRule',
            array_map(static fn (ActiveRuleEntryDto $rule): string => $rule->ruleClass, $listing->rules),
        );
        self::assertContains(
            'missingType.return',
            array_map(static fn (\LTS\PHPQA\PHPStan\Dto\ProjectRecordEntryDto $entry): ?string => $entry->identifier, $listing->projectRecord),
        );
    }

    public function testAnIncludeThatCannotBeFollowedIsAnError(): void
    {
        try {
            new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list(__DIR__ . '/../../assets/ActiveRulesLister/missingIncludeProject');
            self::fail('expected the missing include to be an error');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(
                'Cannot read the PHPStan configuration in full: qaConfig/phpstan.neon includes missing.neon, which does not exist',
                $runtimeException->getMessage(),
            );
        }
    }

    public function testUnparseableNeonIsAnError(): void
    {
        $lister = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());

        $this->expectException(RuntimeException::class);
        $lister->list(__DIR__ . '/../../assets/ActiveRulesLister/unparseableProject');
    }

    public function testARuleWhoseIdentifierTheDocIndexLacksIsListedAndNoted(): void
    {
        $warnings  = new BufferedOutput();
        [$listing] = $this->listWithRuleFile('phpqa-lister-unindexed', "<?php\nnamespace Acme\\Rules;\nfinal class ProbeRule\n{\n    public const IDENTIFIER = 'phpqaci.notInTheIndex';\n}\n", $warnings);

        self::assertSame('phpqaci.notInTheIndex', $listing->rules[0]->identifier);
        self::assertNull($listing->rules[0]->docPath);
        self::assertSame(
            'ActiveRulesLister: Acme\Rules\ProbeRule declares identifier "phpqaci.notInTheIndex" but it did not resolve against the doc index: '
            . 'Unknown rule identifier "phpqaci.notInTheIndex". Known identifiers are listed in ' . self::QA_CI_ROOT . "/docs/phpstan-rules/README.md\n",
            $warnings->fetch(),
        );
    }

    public function testAnInstallerConfigWithNoExtensionsIsNotedLoudly(): void
    {
        $project  = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-ungenerated');
        $warnings = new BufferedOutput();

        try {
            $project->write(self::PROJECT_NEON, self::NO_RULES);
            $project->write('vendor/phpstan/extension-installer/src/GeneratedConfig.php', "<?php\nnamespace PHPStan\\ExtensionInstaller;\nfinal class GeneratedConfig\n{\n    public const EXTENSIONS = array ();\n}\n");
            new ActiveRulesLister(self::QA_CI_ROOT, $warnings)->list($project->path);
        } finally {
            $project->remove();
        }

        self::assertSame(
            "ActiveRulesLister: phpstan/extension-installer's GeneratedConfig.php lists no extensions, so the bundled rule tiers "
            . 'are missing from this listing; run it again after phpstan/extension-installer has run (composer install or update).' . "\n",
            $warnings->fetch(),
        );
    }

    public function testARuleFileThatDoesNotParseIsListedWithoutAnIdentifierAndNoted(): void
    {
        $warnings             = new BufferedOutput();
        [$listing, $ruleFile] = $this->listWithRuleFile('phpqa-lister-unparseable', "<?php\nnamespace Acme\\Rules;\nfinal class ProbeRule\n{\n", $warnings);

        self::assertSame('Acme\Rules\ProbeRule', $listing->rules[0]->ruleClass);
        self::assertNull($listing->rules[0]->identifier);
        self::assertSame(
            'ActiveRulesLister: could not parse ' . $ruleFile . ' while resolving Acme\Rules\ProbeRule::IDENTIFIER: Syntax error, unexpected EOF on line 5' . "\n",
            $warnings->fetch(),
        );
    }

    /**
     * Defence against toolchain-spec clause 7.1/7.2 drift: a lane added
     * ANYWHERE in the shipped ToolRegistry, whatever its phase, must appear in
     * ActiveRulesLister's output without any source change here. The expected
     * set is re-derived from the registry's leaf definitions (minus phpstan,
     * which is covered by the rule listing, not the lane listing).
     */
    public function testEveryRegistryToolNameAppearsAsAPipelineLane(): void
    {
        $expectedLaneNames = [];
        foreach (ToolRegistry::shipped()->all() as $definition) {
            if ('phpstan' === $definition->name) {
                continue;
            }

            $expectedLaneNames[] = $definition->name;
        }

        self::assertNotEmpty($expectedLaneNames, 'Expected at least one registered tool in the tool registry.');

        $lister    = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput());
        $listing   = $lister->list(self::FIXTURE_PROJECT);
        $laneNames = array_map(
            static fn (\LTS\PHPQA\PHPStan\Dto\PipelineLaneDto $lane): string => $lane->name,
            $listing->pipelineLanes,
        );

        foreach ($expectedLaneNames as $expectedLaneName) {
            self::assertContains(
                $expectedLaneName,
                $laneNames,
                \sprintf(
                    'Tool "%s" is registered in ToolRegistry but ActiveRulesLister did not list it as a pipeline lane.',
                    $expectedLaneName,
                ),
            );
        }
    }

    /**
     * A tool the project registers in qaConfig/pipeline.php is a defence of that project,
     * so it is listed with its identifier and the page the project's own index names.
     */
    public function testAToolTheProjectRegistersIsListedWithItsIdentifierAndPage(): void
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-project-tool');

        try {
            $project->write(self::PROJECT_NEON, self::NO_RULES);
            $project->write('qaConfig/pipeline.php', <<<'PHP'
                <?php

                use LTS\PHPQA\Pipeline\Tool\Dto\ToolDefinitionDto;
                use LTS\PHPQA\Pipeline\Tool\PhaseEnum;
                use LTS\PHPQA\Pipeline\Tool\PipelineBuilder;
                use LTS\PHPQA\Tests\Support\StubTool;

                return static fn (PipelineBuilder $pipeline): PipelineBuilder => $pipeline->withTool(
                    new ToolDefinitionDto('projectCheck', ['projectCheck'], 'a check of this project', PhaseEnum::Linting->value, false),
                    new StubTool('projectCheck'),
                );
                PHP);
            $project->write('qaConfig/rule-docs.json', '{"indexes": ["qaConfig/rules.md"]}');
            $project->write('qaConfig/rules.md', "| Identifier | Class | Requirement |\n|---|---|---|\n| `phpqaci.projectCheck` | `ProjectCheck` | [Checked](projectCheck.md) |\n");
            $project->write('qaConfig/projectCheck.md', "# phpqaci.projectCheck\n");

            $lanes = new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project->path)->pipelineLanes;
            $page  = \Safe\realpath($project->path . '/qaConfig/projectCheck.md');
        } finally {
            $project->remove();
        }

        $found = array_values(array_filter($lanes, static fn (\LTS\PHPQA\PHPStan\Dto\PipelineLaneDto $lane): bool => 'projectCheck' === $lane->name));

        self::assertCount(1, $found);
        self::assertSame('phpqaci.projectCheck', $found[0]->identifier);
        self::assertSame('linting', $found[0]->phase);
        self::assertSame($page, $found[0]->docPath);
    }

    public function testAPipelineFileThatCannotBeAppliedIsReportedByName(): void
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create('phpqa-lister-broken-pipeline');

        try {
            $project->write(self::PROJECT_NEON, self::NO_RULES);
            $project->write('qaConfig/pipeline.php', "<?php\n\nreturn static fn (object \$pipeline): object => new \\Acme\\NoSuchTool();\n");

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('qaConfig/pipeline.php could not be applied: Class "Acme\NoSuchTool" not found');

            new ActiveRulesLister(self::QA_CI_ROOT, new NullOutput())->list($project->path);
        } finally {
            $project->remove();
        }
    }

    /**
     * Lists a project whose only rule, Acme\Rules\ProbeRule, is the given file, found the way
     * the lister finds any rule: through a Composer class loader, here one for that project alone.
     *
     * @return array{\LTS\PHPQA\PHPStan\Dto\ActiveDefencesListingDto, string} the listing, and the rule file's path
     */
    private function listWithRuleFile(string $name, string $ruleFile, BufferedOutput $warnings): array
    {
        $project = \LTS\PHPQA\Tests\Support\TempDir::create($name);
        $loader  = new \Composer\Autoload\ClassLoader();

        try {
            $project->write('rules/ProbeRule.php', $ruleFile);
            $project->write(self::PROJECT_NEON, "rules:\n    - Acme\\Rules\\ProbeRule\n");
            $loader->addPsr4('Acme\Rules\\', $project->path . '/rules');
            $loader->register();

            return [new ActiveRulesLister(self::QA_CI_ROOT, $warnings)->list($project->path), $project->path . '/rules/ProbeRule.php'];
        } finally {
            $loader->unregister();
            $project->remove();
        }
    }
}
