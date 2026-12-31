<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Config;

use LogicException;
use LTS\PHPQA\Changelog\ReleaseVersionPolicy;
use LTS\PHPQA\Pipeline\Config\CoverageDriverEnum;
use LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto;
use LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto;
use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use LTS\PHPQA\Pipeline\Config\InfectionDiffModeEnum;
use LTS\PHPQA\Pipeline\Config\PlatformEnum;
use LTS\PHPQA\Pipeline\Config\QaConfigBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(QaConfigBuilder::class)]
#[CoversClass(QaConfigDto::class)]
#[CoversClass(PhpUnitOptionsDto::class)]
#[CoversClass(InfectionOptionsDto::class)]
#[CoversClass(DeadCodeOptionsDto::class)]
#[CoversClass(ProjectPathsDto::class)]
#[CoversClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(EnvironmentReader::class)]
#[UsesClass(ReleaseVersionPolicy::class)]
#[UsesClass(CoverageDriverEnum::class)]
#[Small]
final class QaConfigBuilderTest extends TestCase
{
    private const string PROJECT_TESTS = '/p/tests';

    private const string PROJECT_SRC = '/p/src';

    private const string TEMPLATES_DIR = '/p/templates';

    private const string EXPECTED_LOGIC_EXCEPTION = 'expected LogicException';

    private const string SRC_WATCHED = 'src/';

    private const string DIFF_BASE = 'origin/php8.5';

    private const string ENV_DIFF_BASE = 'origin/main';

    private const string LOCAL_BASE = 'main';

    private const string GENERATED_DIR = 'src/Generated';

    private const string ASSETS_DIR = 'tests/assets';

    private const string ARKITECT_EXCLUDED = 'Quote/API';

    private const string UNANALYSED_DIR = 'migrations';

    private const string README = 'README.md';

    private const string UNANALYSED_REASON ='Symfony container configuration, linted by lint:container';

    #[Test]
    public function defaultsMirrorThePipelineDefaults(): void
    {
        $config = $this->defaults()->build();

        self::assertSame([self::PROJECT_TESTS, self::PROJECT_SRC], $config->pathsToCheck);
        self::assertSame([], $config->pathsToIgnore);
        self::assertSame('4G', $config->memoryLimit);
        self::assertFalse($config->quickTests);
        self::assertTrue($config->phpUnit->coverage);
        self::assertFalse($config->phpUnit->quickTests);
        self::assertFalse($config->phpUnit->iterativeMode);
        self::assertTrue($config->infection->enabled);
        self::assertSame(4, $config->infection->threads);
        self::assertSame(60, $config->infection->minMsi);
        self::assertSame(80, $config->infection->minCoveredMsi);
        self::assertNull($config->infection->diffBase);
        self::assertSame(InfectionDiffModeEnum::Auto, $config->infection->diffMode, 'unset means auto: diff mode on a branch, full on the default branch');
        self::assertSame(80, $config->infection->diffCoveredMsi, 'the diff floor follows the covered-code floor');
        self::assertTrue($config->useComposerAudit);
        self::assertTrue($config->useArkitect);
        self::assertTrue($config->useSensitiveParameterCheck);
        // templates/ on every platform: twigCsFixer is gated on Twig, not Symfony.
        self::assertSame([self::TEMPLATES_DIR], $config->twigDirectories);
        self::assertSame(PlatformEnum::Generic, $config->platform);
    }

    #[Test]
    public function theEnvironmentSeedsEveryAdjustableValue(): void
    {
        $env = new EnvironmentReader([
            'phpqaMemoryLimit'           => '8G',
            'phpqaQuickTests'            => '1',
            'phpUnitCoverage'            => '0',
            'phpUnitQuickTests'          => '1',
            'phpUnitIterativeMode'       => '1',
            'useInfection'               => '0',
            'infectionThreads'           => '2',
            'infectionOnlyCovered'       => '1',
            'mutationScoreIndicator'     => '70',
            'coveredCodeMSI'             => '90',
            'infectionDiffBase'          => self::ENV_DIFF_BASE,
            'infectionDiffCoveredMsi'    => '95',
            'useComposerAudit'           => '0',
            'useArkitect'                => '0',
            'useSensitiveParameterCheck' => '0',
        ]);

        $config = $this->defaults(env: $env)->build();

        self::assertSame('8G', $config->memoryLimit);
        self::assertTrue($config->quickTests);
        self::assertFalse($config->phpUnit->coverage);
        self::assertTrue($config->phpUnit->quickTests);
        self::assertTrue($config->phpUnit->iterativeMode);
        self::assertFalse($config->infection->enabled);
        self::assertSame(2, $config->infection->threads);
        self::assertTrue($config->infection->onlyCovered);
        self::assertSame(70, $config->infection->minMsi);
        self::assertSame(90, $config->infection->minCoveredMsi);
        self::assertSame(self::ENV_DIFF_BASE, $config->infection->diffBase);
        self::assertSame(InfectionDiffModeEnum::Ref, $config->infection->diffMode);
        self::assertSame(95, $config->infection->diffCoveredMsi);
        self::assertFalse($config->useComposerAudit);
        self::assertFalse($config->useArkitect);
        self::assertFalse($config->useSensitiveParameterCheck);
    }

    #[Test]
    public function aSpecifiedPathReplacesThePathsToCheck(): void
    {
        $config = $this->defaults(specifiedPath: 'src/Domain')->build();

        self::assertSame(['/p/src/Domain'], $config->pathsToCheck);
        self::assertSame('src/Domain', $config->specifiedPath);
    }

    #[Test]
    public function withoutACoverageDriverCoverageAndInfectionAreForcedOff(): void
    {
        $config = $this->defaults(coverageDriver: CoverageDriverEnum::None)->withPhpUnitCoverage(true)->withInfection(true)->build();

        self::assertSame(CoverageDriverEnum::None, $config->coverageDriver);
        self::assertFalse($config->phpUnit->coverage);
        self::assertFalse($config->infection->enabled);
    }

    #[Test]
    #[DataProvider('coverageDrivers')]
    public function eitherCoverageDriverKeepsCoverageAndInfectionOnAndIsCarriedToTheConfig(CoverageDriverEnum $driver): void
    {
        $config = $this->defaults(coverageDriver: $driver)->withPhpUnitCoverage(true)->withInfection(true)->build();

        self::assertSame($driver, $config->coverageDriver);
        self::assertTrue($config->phpUnit->coverage);
        self::assertTrue($config->infection->enabled);
        // An adjustment rebuilds the builder; the driver survives it.
        self::assertSame($driver, $this->defaults(coverageDriver: $driver)->withMemoryLimit('1G')->build()->coverageDriver);
    }

    /** @return iterable<string, array{CoverageDriverEnum}> */
    public static function coverageDrivers(): iterable
    {
        yield 'pcov' => [CoverageDriverEnum::Pcov];
        yield 'xdebug' => [CoverageDriverEnum::Xdebug];
    }

    /** A floor the project set and no driver can measure has to fail, so the lane still has to run. */
    #[Test]
    public function aProjectsOwnFloorWithNoCoverageDriverCannotBeEnforced(): void
    {
        $none = CoverageDriverEnum::None;
        foreach ([
            'msi variable'        => $this->defaults(env: new EnvironmentReader(['mutationScoreIndicator' => '60']), coverageDriver: $none),
            'covered variable'    => $this->defaults(env: new EnvironmentReader(['coveredCodeMSI' => '80']), coverageDriver: $none),
            'diff variable'       => $this->defaults(env: new EnvironmentReader(['infectionDiffCoveredMsi' => '80']), coverageDriver: $none),
            'withInfectionFloors' => $this->defaults(coverageDriver: $none)->withInfectionFloors(60, 80),
            'diff floor'          => $this->defaults(coverageDriver: $none)->withInfectionDiffBase('main', 90),
        ] as $how => $builder) {
            $infection = $builder->build()->infection;

            self::assertTrue($infection->floorsUnenforceable, $how);
            self::assertTrue($infection->laneRuns(), $how);
            self::assertFalse($infection->enabled, $how);
        }
    }

    #[Test]
    public function aShippedFloorOrOneTurnedOffByConfigIsNotAFailure(): void
    {
        $none = CoverageDriverEnum::None;
        foreach ([
            'shipped floors'    => $this->defaults(coverageDriver: $none),
            'diff base only'    => $this->defaults(coverageDriver: $none)->withInfectionDiffBase('main'),
            'coverage off'      => $this->defaults(coverageDriver: $none)->withInfectionFloors(60, 80)->withPhpUnitCoverage(false),
            'infection off'     => $this->defaults(coverageDriver: $none)->withInfectionFloors(60, 80)->withInfection(false),
            'a driver is there' => $this->defaults()->withInfectionFloors(60, 80),
        ] as $why => $builder) {
            self::assertFalse($builder->build()->infection->floorsUnenforceable, $why);
        }

        self::assertTrue($this->defaults()->build()->infection->laneRuns());
        self::assertFalse($this->defaults(coverageDriver: $none)->build()->infection->laneRuns());
    }

    /** Copying the template must not count as choosing a floor: it only shows the shipped ones. */
    #[Test]
    public function theConfigTemplateSetsNoMutationFloor(): void
    {
        $template = \Safe\file_get_contents(__DIR__ . '/../../../../templates/qaConfig-qa.php');

        self::assertStringContainsString('// ->withInfectionFloors(msi: 60, coveredMsi: 80)', $template);
        self::assertSame(0, \Safe\preg_match('/^\s*->withInfection(Floors|DiffBase)\(/m', $template));
    }

    #[Test]
    public function turningCoverageOffTurnsInfectionOff(): void
    {
        $config = $this->defaults()->withPhpUnitCoverage(false)->build();

        self::assertFalse($config->phpUnit->coverage);
        self::assertFalse($config->infection->enabled);
    }

    #[Test]
    public function withersReturnNewInstancesAndLeaveTheOriginalAlone(): void
    {
        $base     = $this->defaults();
        $adjusted = $base
            ->withMemoryLimit('16G')
            ->withIgnoredPaths(self::ASSETS_DIR, self::GENERATED_DIR)
            ->withCheckedPaths('lib')
            ->withInfectionFloors(msi: 82, coveredMsi: 84)
            ->withInfectionThreads(0)
            ->withInfectionDiffBase(self::DIFF_BASE, 95)
            ->withComposerAudit(false)
            ->withArkitect(false)
            ->withArkitectExcludedPaths(self::ARKITECT_EXCLUDED)
            ->withSensitiveParameterCheck(false)
            ->withTwigDirectories('templates', '/abs/views')
            ->withYamlDirectories('config')
        ;

        self::assertSame('4G', $base->build()->memoryLimit);

        $config = $adjusted->build();
        self::assertSame('16G', $config->memoryLimit);
        self::assertSame([self::ASSETS_DIR, self::GENERATED_DIR], $config->pathsToIgnore);
        self::assertSame([self::PROJECT_TESTS, self::PROJECT_SRC, '/p/lib'], $config->pathsToCheck);
        self::assertSame(82, $config->infection->minMsi);
        self::assertSame(84, $config->infection->minCoveredMsi);
        self::assertSame(1, $config->infection->threads);
        self::assertSame(self::DIFF_BASE, $config->infection->diffBase);
        self::assertSame(95, $config->infection->diffCoveredMsi);
        self::assertFalse($config->useComposerAudit);
        self::assertFalse($config->useArkitect);
        self::assertSame([self::ARKITECT_EXCLUDED], $config->arkitectExcludePaths);
        self::assertFalse($config->useSensitiveParameterCheck);
        self::assertSame([self::TEMPLATES_DIR, '/abs/views'], $config->twigDirectories);
        self::assertSame(['/p/config'], $config->yamlDirectories);
    }

    #[Test]
    public function aSpecifiedPathReplacesTheCheckedPathsWhateverWithCheckedPathsAdds(): void
    {
        $config = $this->defaults(specifiedPath: 'tests/Large/Parity/XTest.php')
            ->withCheckedPaths('apps')
            ->withCheckedPaths('config', '/more')
            ->build()
        ;

        self::assertSame(['/p/tests/Large/Parity/XTest.php'], $config->pathsToCheck);
    }

    #[Test]
    public function withoutASpecifiedPathWithCheckedPathsStillAppends(): void
    {
        $config = $this->defaults()->withCheckedPaths('apps')->build();

        self::assertSame([self::PROJECT_TESTS, self::PROJECT_SRC, '/p/apps'], $config->pathsToCheck);
    }

    #[Test]
    public function everyWitherOverridesItsDefaultAndTheListWithersAccumulate(): void
    {
        $config = $this->defaults()
            ->withIgnoredPaths(self::ASSETS_DIR)
            ->withIgnoredPaths(self::GENERATED_DIR, 'var/')
            ->withCheckedPaths('/lib', 'tools')
            ->withPhpUnitIterativeMode(true)
            ->withInfection(false)
            ->withInfectionDiffBase(self::DIFF_BASE)
            ->withTypeCoverageFloors(returnType: 90, constantType: 100)
            ->withArkitectExcludedPaths(self::ARKITECT_EXCLUDED, 'Legacy')
            ->withArkitectExcludedPaths('Generated')
            ->withYamlDirectories('cfg')
            ->withShellCheckGlobs('scripts/*.bash', 'ci.bash')
            ->withShellCheckGlobs('bin/*')
            ->withDeadCodeDetection(true)
            ->withDeadCodeEntryPoints('bin/console', 'bin/tool')
            ->build()
        ;

        self::assertSame([self::ASSETS_DIR, self::GENERATED_DIR, 'var/'], $config->pathsToIgnore);
        self::assertSame([self::PROJECT_TESTS, self::PROJECT_SRC, '/p/lib', '/p/tools'], $config->pathsToCheck);
        self::assertTrue($config->phpUnit->iterativeMode);
        self::assertFalse($config->infection->enabled);
        self::assertSame(self::DIFF_BASE, $config->infection->diffBase);
        self::assertSame(80, $config->infection->diffCoveredMsi);
        self::assertSame(90, $config->typeCoverage->returnType);
        self::assertNull($config->typeCoverage->paramType);
        self::assertSame(100, $config->typeCoverage->constantType);
        self::assertSame([self::ARKITECT_EXCLUDED, 'Legacy', 'Generated'], $config->arkitectExcludePaths);
        self::assertSame(['/p/cfg'], $config->yamlDirectories);
        self::assertSame(['scripts/*.bash', 'ci.bash', 'bin/*'], $config->shellCheckGlobs);
        self::assertSame(['/p/bin/console', '/p/bin/tool'], $config->deadCode->entryPoints);
    }

    #[Test]
    public function theDiffFloorFollowsTheProjectsCoveredFloorUnlessGivenItsOwn(): void
    {
        $following = $this->defaults()->withInfectionFloors(msi: 70, coveredMsi: 85)->withInfectionDiffBase(self::DIFF_BASE)->build();
        self::assertSame(85, $following->infection->diffCoveredMsi);

        $own = $this->defaults(env: new EnvironmentReader(['infectionDiffCoveredMsi' => '92']))->withInfectionFloors(msi: 70, coveredMsi: 85)->build();
        self::assertSame(92, $own->infection->diffCoveredMsi);
    }

    #[Test]
    public function aHundredPercentFloorIsRefused(): void
    {
        $refused = [
            'mutationScoreIndicator / withInfectionFloors(msi) is 100'                  => $this->defaults()->withInfectionFloors(msi: 100, coveredMsi: 80),
            'coveredCodeMSI / withInfectionFloors(coveredMsi) is 100'                   => $this->defaults()->withInfectionFloors(msi: 60, coveredMsi: 100),
            'infectionDiffCoveredMsi / withInfectionDiffBase(ref, coveredMsi) is 100'   => $this->defaults()->withInfectionDiffBase(self::DIFF_BASE, 100),
            'is 101; an MSI floor must be below 100'                                    => $this->defaults()->withInfectionFloors(msi: 60, coveredMsi: 101),
        ];
        foreach ($refused as $named => $builder) {
            try {
                $builder->build();
                self::fail('a floor of 100 or more must be refused: ' . $named);
            } catch (LogicException $logicException) {
                self::assertStringContainsString($named, $logicException->getMessage());
                self::assertStringContainsString('equivalent mutants', $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function ninetyNineIsAFloor(): void
    {
        self::assertSame(99, $this->defaults()->withInfectionFloors(msi: 99, coveredMsi: 99)->build()->infection->minCoveredMsi);
    }

    #[Test]
    public function aProjectDiffBaseWinsOverTheEnvironmentOne(): void
    {
        $config = $this->defaults(env: new EnvironmentReader(['infectionDiffBase' => self::ENV_DIFF_BASE]))->withInfectionDiffBase(self::DIFF_BASE, 90)->build();

        self::assertSame(self::DIFF_BASE, $config->infection->diffBase);
        self::assertSame(90, $config->infection->diffCoveredMsi);
    }

    #[Test]
    public function theEnvironmentKeywordFullForcesAFullRun(): void
    {
        $infection = $this->defaults(env: new EnvironmentReader(['infectionDiffBase' => 'full']))->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Full, $infection->diffMode);
        self::assertNull($infection->diffBase);
    }

    #[Test]
    public function theEnvironmentKeywordAutoIsTheDefault(): void
    {
        $infection = $this->defaults(env: new EnvironmentReader(['infectionDiffBase' => 'auto']))->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Auto, $infection->diffMode);
        self::assertNull($infection->diffBase);
    }

    #[Test]
    public function withInfectionFullRunForcesAFullRunOverAnEnvironmentBase(): void
    {
        $infection = $this->defaults(env: new EnvironmentReader(['infectionDiffBase' => self::ENV_DIFF_BASE]))->withInfectionFullRun()->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Full, $infection->diffMode);
        self::assertNull($infection->diffBase, 'a full run carries no base');
    }

    #[Test]
    public function aNullDiffBaseMeansAutoEvenOverAnEnvironmentBaseOrAFullRun(): void
    {
        $overEnv  = $this->defaults(env: new EnvironmentReader(['infectionDiffBase' => self::ENV_DIFF_BASE]))->withInfectionDiffBase(null)->build()->infection;
        $overFull = $this->defaults()->withInfectionFullRun()->withInfectionDiffBase(null, 91)->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Auto, $overEnv->diffMode);
        self::assertNull($overEnv->diffBase);
        self::assertSame(InfectionDiffModeEnum::Auto, $overFull->diffMode);
        self::assertSame(91, $overFull->diffCoveredMsi, 'the floor argument still applies to the diff auto mode chooses');
    }

    #[Test]
    public function anExplicitRefAfterAFullRunIsARefRun(): void
    {
        $infection = $this->defaults()->withInfectionFullRun()->withInfectionDiffBase(self::DIFF_BASE)->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Ref, $infection->diffMode);
        self::assertSame(self::DIFF_BASE, $infection->diffBase);
    }

    #[Test]
    public function anUnrelatedWitherKeepsTheDiffMode(): void
    {
        $full = $this->defaults()->withInfectionFullRun()->withInfectionThreads(2)->build()->infection;
        $ref  = $this->defaults()->withInfectionDiffBase(self::DIFF_BASE)->withInfectionThreads(2)->build()->infection;

        self::assertSame(InfectionDiffModeEnum::Full, $full->diffMode);
        self::assertSame(InfectionDiffModeEnum::Ref, $ref->diffMode);
        self::assertSame(self::DIFF_BASE, $ref->diffBase);
    }

    #[Test]
    public function theOptionsDerivedTheModeFromTheBaseWhenNotGivenOne(): void
    {
        self::assertSame(InfectionDiffModeEnum::Ref, $this->options('origin/main', null)->diffMode);
        self::assertSame(InfectionDiffModeEnum::Auto, $this->options(null, null)->diffMode);
        self::assertSame(InfectionDiffModeEnum::Full, $this->options(null, InfectionDiffModeEnum::Full)->diffMode);
        self::assertSame(InfectionDiffModeEnum::Auto, $this->options(null, InfectionDiffModeEnum::Auto)->diffMode);
        self::assertSame(InfectionDiffModeEnum::Ref, $this->options(self::LOCAL_BASE, InfectionDiffModeEnum::Ref)->diffMode);
    }

    #[Test]
    public function theOptionsRefuseAModeThatContradictsTheBase(): void
    {
        $contradictions = [
            'a ref run needs a base'            => [null, InfectionDiffModeEnum::Ref],
            'a full run carries no base'        => [self::LOCAL_BASE, InfectionDiffModeEnum::Full],
            'an auto run carries no fixed base' => [self::LOCAL_BASE, InfectionDiffModeEnum::Auto],
        ];
        foreach ($contradictions as $named => [$base, $mode]) {
            try {
                $this->options($base, $mode);
                self::fail('expected the contradiction to be refused: ' . $named);
            } catch (LogicException $logicException) {
                self::assertStringContainsString('InfectionOptionsDto', $logicException->getMessage(), $named);
            }
        }
    }

    #[Test]
    public function infectionMutatesUncoveredCodeTooByDefault(): void
    {
        self::assertFalse($this->defaults()->build()->infection->onlyCovered);
    }

    #[Test]
    public function deadCodeDetectionIsOffByDefaultWithNoEntryPoints(): void
    {
        $deadCode = $this->defaults()->build()->deadCode;

        self::assertFalse($deadCode->enabled);
        self::assertSame([], $deadCode->entryPoints);
    }

    #[Test]
    public function enablingDeadCodeDetectionWithoutAnEntryPointDecisionRefusesToBuild(): void
    {
        try {
            $this->defaults()->withDeadCodeDetection(true)->build();
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertStringContainsString('withDeadCodeEntryPoints(...)', $logicException->getMessage());
        }
    }

    #[Test]
    public function deadCodeEntryPointsAreResolvedUnderTheProjectRootAndAccumulate(): void
    {
        $config = $this->defaults()
            ->withDeadCodeDetection(true)
            ->withDeadCodeEntryPoints('bin/console')
            ->withDeadCodeEntryPoints('/abs/tool')
            ->build()
        ;

        self::assertTrue($config->deadCode->enabled);
        self::assertSame(['/p/bin/console', '/abs/tool'], $config->deadCode->entryPoints);
    }

    #[Test]
    public function optingOutOfEntryPointsIsAnExplicitEmptyList(): void
    {
        $config = $this->defaults()->withDeadCodeDetection(true)->withoutDeadCodeEntryPoints()->build();

        self::assertTrue($config->deadCode->enabled);
        self::assertSame([], $config->deadCode->entryPoints);
    }

    #[Test]
    public function theChangelogCheckIsOffByDefaultWithNothingWatched(): void
    {
        $config = $this->defaults()->build();

        self::assertFalse($config->useChangelogCheck);
        self::assertSame([], $config->changelogWatchedPaths);
    }

    #[Test]
    public function releasesFollowSemanticVersioningUnlessTheProjectDeclaresOtherwise(): void
    {
        self::assertEquals(ReleaseVersionPolicy::semanticVersioning(), $this->defaults()->build()->releaseVersionPolicy);

        $locked = ReleaseVersionPolicy::lockedMajorFromPhpRequirement();
        self::assertSame($locked, $this->defaults()->withReleaseVersionPolicy($locked)->build()->releaseVersionPolicy);
        self::assertSame($locked, $this->defaults()->withReleaseVersionPolicy(ReleaseVersionPolicy::semanticVersioning('v'))->withReleaseVersionPolicy($locked)->build()->releaseVersionPolicy);
    }

    #[Test]
    public function enablingTheChangelogCheckWithoutWatchedPathsRefusesToBuild(): void
    {
        try {
            $this->defaults()->withChangelogCheck(true)->build();
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertStringContainsString('withChangelogWatchedPaths(...)', $logicException->getMessage());
        }

        try {
            $this->defaults(env: new EnvironmentReader(['useChangelogCheck' => '1']))->build();
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertStringContainsString('useChangelogCheck=1', $logicException->getMessage());
        }
    }

    #[Test]
    public function changelogWatchedPathsAccumulateAndTheEnvironmentCanSwitchTheCheckOn(): void
    {
        $config = $this->defaults(env: new EnvironmentReader(['useChangelogCheck' => 'true']))
            ->withChangelogWatchedPaths(self::SRC_WATCHED, 'composer.json')
            ->withChangelogWatchedPaths('bin/')
            ->build()
        ;

        self::assertTrue($config->useChangelogCheck);
        self::assertSame([self::SRC_WATCHED, 'composer.json', 'bin/'], $config->changelogWatchedPaths);
        self::assertFalse($this->defaults()->withChangelogWatchedPaths(self::SRC_WATCHED)->withChangelogCheck(false)->build()->useChangelogCheck);
    }

    #[Test]
    public function aConfigConstructedWithoutTheChangelogSettingsHasTheLaneOff(): void
    {
        $built  = $this->defaults()->withChangelogCheck(true)->withChangelogWatchedPaths(self::SRC_WATCHED)->build();
        $config = new QaConfigDto(
            paths: $built->paths,
            platform: $built->platform,
            ci: $built->ci,
            readOnly: $built->readOnly,
            aggregate: $built->aggregate,
            jsonOutput: $built->jsonOutput,
            agentMode: $built->agentMode,
            singleTool: $built->singleTool,
            specifiedPath: $built->specifiedPath,
            pathsToCheck: $built->pathsToCheck,
            pathsToIgnore: $built->pathsToIgnore,
            phpBinPath: $built->phpBinPath,
            memoryLimit: $built->memoryLimit,
            coverageDriver: $built->coverageDriver,
            quickTests: $built->quickTests,
            halfCpuThreads: $built->halfCpuThreads,
            phpUnit: $built->phpUnit,
            infection: $built->infection,
            useComposerAudit: $built->useComposerAudit,
            typeCoverage: $built->typeCoverage,
            useArkitect: $built->useArkitect,
            arkitectExcludePaths: $built->arkitectExcludePaths,
            useSensitiveParameterCheck: $built->useSensitiveParameterCheck,
            twigDirectories: $built->twigDirectories,
            yamlDirectories: $built->yamlDirectories,
            shellCheckGlobs: $built->shellCheckGlobs,
            deadCode: $built->deadCode,
        );

        self::assertFalse($config->useChangelogCheck);
        self::assertSame([], $config->changelogWatchedPaths);
        self::assertEquals(ReleaseVersionPolicy::semanticVersioning(), $config->releaseVersionPolicy);
    }

    #[Test]
    public function nothingIsDeclaredUnanalysedByDefault(): void
    {
        self::assertSame([], $this->defaults()->build()->unanalysedPaths);
    }

    #[Test]
    public function unanalysedPathsAccumulateNormalisedAndKeepTheirReasons(): void
    {
        $config = $this->defaults()
            ->withUnanalysedPath('config/', self::UNANALYSED_REASON)
            ->withUnanalysedPath('./rector.php', 'Rector configuration, loaded by Rector itself')
            ->build()
        ;

        self::assertSame(
            ['config' => self::UNANALYSED_REASON, 'rector.php' => 'Rector configuration, loaded by Rector itself'],
            $config->unanalysedPaths,
        );
    }

    /**
     * The reason is an argument rather than a comment so it cannot be left
     * out, and is printed on every run beside the path it excuses.
     */
    #[Test]
    public function anUnanalysedPathIsRefusedWithoutAReasonOfAtLeastTwoWords(): void
    {
        foreach (['', '   ', 'legacy'] as $reason) {
            try {
                $this->defaults()->withUnanalysedPath(self::UNANALYSED_DIR, $reason);
                self::fail(self::EXPECTED_LOGIC_EXCEPTION . ' for reason "' . $reason . '"');
            } catch (LogicException $logicException) {
                self::assertStringContainsString("withUnanalysedPath('migrations'", $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function theProjectRootOrAPathLeavingItCannotBeDeclaredUnanalysed(): void
    {
        foreach (['', '.', './', '/', '../shared', 'config/../src'] as $path) {
            try {
                $this->defaults()->withUnanalysedPath($path, self::UNANALYSED_REASON);
                self::fail(self::EXPECTED_LOGIC_EXCEPTION . ' for path "' . $path . '"');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('withUnanalysedPath(', $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function aPathDeclaredUnanalysedTwiceIsRefused(): void
    {
        $once = $this->defaults()->withUnanalysedPath(self::UNANALYSED_DIR, self::UNANALYSED_REASON);

        try {
            $once->withUnanalysedPath(self::UNANALYSED_DIR . '/', self::UNANALYSED_REASON);
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertStringContainsString('declared unanalysed twice', $logicException->getMessage());
        }
    }

    #[Test]
    public function aReasonOfExactlyTwoWordsIsAcceptedAndStoredTrimmed(): void
    {
        $config = $this->defaults()->withUnanalysedPath(self::UNANALYSED_DIR, "  generated code\n")->build();

        self::assertSame([self::UNANALYSED_DIR => 'generated code'], $config->unanalysedPaths);
    }

    /** A NUL byte is not whitespace to the word split, so only the trim keeps it from counting as a word. */
    #[Test]
    public function aOneWordReasonEdgedWithANulByteIsStillRefused(): void
    {
        try {
            $this->defaults()->withUnanalysedPath(self::UNANALYSED_DIR, "\0 legacy");
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertStringContainsString('needs a reason of at least two words', $logicException->getMessage());
        }
    }

    #[Test]
    public function anUnanalysedPathIsNormalisedOfSurroundingWhitespaceAndRepeatedSlashes(): void
    {
        $config = $this->defaults()
            ->withUnanalysedPath(' legacy/ ', self::UNANALYSED_REASON)
            ->withUnanalysedPath('.//' . self::UNANALYSED_DIR, self::UNANALYSED_REASON)
            ->build()
        ;

        self::assertSame(['legacy' => self::UNANALYSED_REASON, self::UNANALYSED_DIR => self::UNANALYSED_REASON], $config->unanalysedPaths);
    }

    #[Test]
    public function theUnanalysedPathRefusalsNameTheCallAndExplainThemselves(): void
    {
        try {
            $this->defaults()->withUnanalysedPath('../shared', self::UNANALYSED_REASON);
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertSame(
                "withUnanalysedPath('../shared', ...) must name a directory or file inside the project: the project root, or a path leaving it, would excuse PHP nobody has looked at.",
                $logicException->getMessage(),
            );
        }

        try {
            $this->defaults()->withUnanalysedPath(self::UNANALYSED_DIR, 'legacy');
            self::fail(self::EXPECTED_LOGIC_EXCEPTION);
        } catch (LogicException $logicException) {
            self::assertSame(
                "withUnanalysedPath('migrations', ...) needs a reason of at least two words: it is printed beside the path on every run, and is the only record of why this PHP is not analysed.",
                $logicException->getMessage(),
            );
        }
    }

    /**
     * PHP collects named arguments to a variadic under string keys; every
     * list the built config carries is still a list.
     */
    #[Test]
    public function theListWithersReturnListsWhenCalledWithNamedArguments(): void
    {
        $named  = ['first' => 'one', 'second' => 'two'];
        $config = $this->defaults()
            ->withIgnoredPaths(...$named)
            ->withCheckedPaths(...$named)
            ->withArkitectExcludedPaths(...$named)
            ->withShellCheckGlobs(...$named)
            ->withChangelogWatchedPaths(...$named)
            ->withTwigDirectories(...$named)
            ->withYamlDirectories(...$named)
            ->withMarkdownFormatPaths(...$named)
            ->withDeadCodeDetection(true)
            ->withDeadCodeEntryPoints(...$named)
            ->build()
        ;

        $relative = ['one', 'two'];
        $absolute = ['/p/one', '/p/two'];
        self::assertSame($relative, $config->pathsToIgnore);
        self::assertSame([self::PROJECT_TESTS, self::PROJECT_SRC, ...$absolute], $config->pathsToCheck);
        self::assertSame($relative, $config->arkitectExcludePaths);
        self::assertSame($relative, $config->shellCheckGlobs);
        self::assertSame($relative, $config->changelogWatchedPaths);
        self::assertSame($absolute, $config->twigDirectories);
        self::assertSame($absolute, $config->yamlDirectories);
        self::assertSame($relative, $config->markdownFormatPaths);
        self::assertSame($absolute, $config->deadCode->entryPoints);
    }

    #[Test]
    public function markdownFormatPathsDefaultToTheProjectsOwnMarkdownAndAreReplacedNotAccumulated(): void
    {
        self::assertSame([self::README, 'CLAUDE.md', 'CHANGELOG.md', 'docs', 'CLAUDE'], $this->defaults()->build()->markdownFormatPaths);

        $config = $this->defaults()->withMarkdownFormatPaths('docs')->withMarkdownFormatPaths(self::README, 'guides')->build();
        self::assertSame([self::README, 'guides'], $config->markdownFormatPaths);
    }

    #[Test]
    public function aLaterDiffFloorReplacesAnEarlierOne(): void
    {
        $config = $this->defaults()->withInfectionDiffBase(self::DIFF_BASE, 95)->withInfectionDiffBase(self::DIFF_BASE, 90)->build();

        self::assertSame(90, $config->infection->diffCoveredMsi);
    }

    #[Test]
    public function everyPlatformGetsTheTwigAndYamlDirectoriesByDefault(): void
    {
        foreach (PlatformEnum::cases() as $platform) {
            $config = $this->defaults(platform: $platform)->build();

            self::assertSame([self::TEMPLATES_DIR], $config->twigDirectories, $platform->name);
            self::assertSame(['/p/config'], $config->yamlDirectories, $platform->name);
        }
    }

    #[Test]
    public function halfCpuThreadsIsNeverBelowOne(): void
    {
        self::assertSame(1, $this->defaults(halfCpu: 0)->build()->halfCpuThreads);
    }

    private function options(?string $diffBase, ?InfectionDiffModeEnum $diffMode): InfectionOptionsDto
    {
        return new InfectionOptionsDto(
            enabled: true,
            threads: 1,
            onlyCovered: false,
            minMsi: 60,
            minCoveredMsi: 80,
            diffBase: $diffBase,
            diffCoveredMsi: 80,
            diffMode: $diffMode,
        );
    }

    private function defaults(
        ?EnvironmentReader $env = null,
        ?string $specifiedPath = null,
        CoverageDriverEnum $coverageDriver = CoverageDriverEnum::Xdebug,
        PlatformEnum $platform = PlatformEnum::Generic,
        int $halfCpu = 4,
    ): QaConfigBuilder {
        $paths = new ProjectPathsDto(
            projectRoot: '/p',
            libraryRoot: '/lib',
            binDir: '/p/vendor/bin',
            srcDir: self::PROJECT_SRC,
            testsDir: self::PROJECT_TESTS,
            projectConfigDir: '/p/qaConfig',
            varDir: '/p/var/qa',
            cacheDir: '/p/var/qa/cache',
            pharDir: '/lib/vendor-phar',
            configDefaultsDir: '/lib/configDefaults',
        );

        return QaConfigBuilder::defaults(
            paths: $paths,
            platform: $platform,
            env: $env ?? new EnvironmentReader([]),
            phpBinPath: '/usr/bin/php',
            coverageDriver: $coverageDriver,
            halfCpuThreads: $halfCpu,
            ci: true,
            readOnly: true,
            aggregate: true,
            jsonOutput: false,
            agentMode: false,
            singleTool: null,
            specifiedPath: $specifiedPath,
        );
    }
}
