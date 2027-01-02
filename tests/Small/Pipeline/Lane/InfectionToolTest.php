<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use Closure;
use LTS\PHPQA\Pipeline\Config\CoverageDriverEnum;
use LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use LTS\PHPQA\Pipeline\Config\QaConfigBuilder;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitBranches;
use LTS\PHPQA\Pipeline\Lane\Infection\CommentOnlyChange;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionDiffBaseDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionDiffFilterDto;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionArguments;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionDiffBaseResolver;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionDiffFilter;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionFullRunTriggers;
use LTS\PHPQA\Pipeline\Lane\Infection\PreloadedSourceFinder;
use LTS\PHPQA\Pipeline\Lane\Infection\TestSourceMirror;
use LTS\PHPQA\Pipeline\Lane\Infection\VacuousKillDetector;
use LTS\PHPQA\Pipeline\Lane\InfectionTool;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use LTS\PHPQA\Tests\Support\FakeIncludedFilesProbe;
use LTS\PHPQA\Tests\Support\UnopenableStreamWrapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(InfectionTool::class)]
#[UsesClass(InfectionArguments::class)]
#[UsesClass(InfectionDiffFilter::class)]
#[UsesClass(InfectionDiffFilterDto::class)]
#[UsesClass(InfectionDiffBaseResolver::class)]
#[UsesClass(InfectionDiffBaseDto::class)]
#[UsesClass(TestSourceMirror::class)]
#[UsesClass(CommentOnlyChange::class)]
#[UsesClass(InfectionFullRunTriggers::class)]
#[UsesClass(GitBranches::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\IgnoredPathsInfectionConfig::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(EnvironmentReader::class)]
#[UsesClass(CoverageDriverEnum::class)]
#[UsesClass(QaConfigBuilder::class)]
#[UsesClass(VacuousKillDetector::class)]
#[UsesClass(PreloadedSourceFinder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\InfectionSourceScope::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\Dto\VacuousKillDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\Dto\KillJudgementDto::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto::class)]
#[UsesClass(ToolContext::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[UsesClass(\LTS\PHPQA\Filesystem\DirectoryTree::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\ShardedInfectionRun::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\MutantListing::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto::class)]
#[Small]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
final class InfectionToolTest extends TestCase
{
    private const string COVERAGE_XML_INDEX_XML = 'var/qa/phpunit_logs/coverage-xml/index.xml';

    private const string MINIMAL_XML = '<x/>';

    private const string INFECTION = 'infection';

    private const string COVERED_FLOOR_ARG = '--min-covered-msi=76';

    private const string SRC_DIR = '/src';

    private const string PROJECT_CONFIG = 'qaConfig/infection.json';

    private const string CONFIGURATION_ARG = '--configuration=';

    private const string LEGACY = 'src/Legacy';

    private const string LEGACY_OLD = 'src/Legacy/Old.php';

    private const string SRC_CONFIG = '{"source": {"directories": ["../src"]}}';

    // This repository's own exclude: a regex, as Finder reads a string with matching delimiters.
    private const string PLUGIN_EXCLUDED_CONFIG = '{"source": {"directories": ["../src"], "excludes": ["/ComposerPlugin/"]}}';

    private const string PLUGIN_SRC = 'src/ComposerPlugin/Plugin.php';

    private const string PLUGIN_EXCLUDED_LINE = '           ' . self::PLUGIN_SRC . ' (excluded by source.excludes "/ComposerPlugin/")' . "\n";

    private const string PHP_OPEN = '<?php';

    // A full run unless a test says otherwise: auto mode's git probes are tested on their own below.
    private const array FLOORS = ['mutationScoreIndicator' => '74', 'coveredCodeMSI' => '76', 'infectionThreads' => '4', 'infectionDiffBase' => 'full'];

    private const array AUTO = [...self::FLOORS, 'infectionDiffBase' => 'auto'];

    private const string PHPUNIT_LOGS = '/var/qa/phpunit_logs';

    private const string COVERAGE_XML_DIR = self::PHPUNIT_LOGS . '/coverage-xml';

    private const array PHP_PREFIX = ['/usr/bin/php', '-d', 'memory_limit=4G', '-d', 'display_errors=stderr'];

    private const string IDENTIFIER_FOOTER ="\n🪪  phpqaci.infection  (vendor/bin/rule-doc phpqaci.infection)\n";

    private const string GIT_STATUS_CLEAN = '';

    private const string NO_PREFIX = "\n";

    private const string FEATURE_BRANCH = "feature/x\n";

    private const string ORIGIN_DEFAULT = "ref: refs/heads/main\tHEAD\n";

    private const string MERGE_BASE = "abc1234\n";

    private const string COMMITTED_SRC = 'src/Committed.php';

    private const string LOG_ALL = '--log-verbosity=all';

    private const string TESTS_DIR = '/tests';

    private const string RESOLVED = "abc\n";

    private const string FULL_FLOOR_ARG = '--min-msi=74';

    private const string JSON_LOG = 'var/qa/infection/infection-log.json';

    private const string STALE = 'stale';

    private const string PHPUNIT_HEADER = "PHPUnit 13.4.1 by Sebastian Bergmann and contributors.\n\nRuntime:       PHP 8.5.11\n\n";

    // What a mutant run printed when the suite could not start under Infection (issue #122).
    private const string NO_TESTS_EXECUTED = self::PHPUNIT_HEADER . "There was 1 PHPUnit test runner warning:\n\n1) Bootstrapping of extension X failed\n\nNo tests executed!";

    private const string REAL_KILL = self::PHPUNIT_HEADER . "F\n\nFAILURES!\nTests: 1, Assertions: 1, Failures: 1.";

    private const string FIRST_SHARD = '1/2';

    private ContextFactory $factory;

    private string $root;

    private FakeIncludedFilesProbe $probe;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
        $this->root    = $this->factory->project->path;
        // The shipped default names the consumer's src/ from under vendor/, which is not this fixture's.
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function withoutACoverageDriverTheLaneSkips(): void
    {
        $result = $this->tool()->run($this->context($this->factory->builder(coverageDriver: CoverageDriverEnum::None)));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame('no coverage driver (pcov or Xdebug)', $result->summary);
        self::assertSame([], $this->factory->processes->specs);
        self::assertStringContainsString('Infection: no coverage driver (pcov or Xdebug) is loaded', $this->factory->output->fetch());
    }

    #[Test]
    public function withoutACoverageDriverAProjectsOwnFloorFailsTheLane(): void
    {
        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS, coverageDriver: CoverageDriverEnum::None)));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame([], $this->factory->processes->specs);
        self::assertStringContainsString('the mutation floors this project set cannot be enforced', $this->factory->output->fetch());
    }

    #[Test]
    public function aSingleToolRunGeneratesFreshCoverageWithPcovOverTheProjectAndXdebugOff(): void
    {
        $this->factory->processes->willSucceed('OK (3 tests)')->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS, singleTool: self::INFECTION, coverageDriver: CoverageDriverEnum::Pcov)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('generating fresh coverage (pcov)', $printed);

        $coverage = $this->factory->processes->specs[0];
        self::assertSame([
            ...self::PHP_PREFIX,
            '-d', 'pcov.enabled=1', '-d', 'pcov.directory=' . $this->root, '-d', 'pcov.exclude=~^' . preg_quote($this->root . '/vendor/', '~') . '~',
            '-f', $this->root . '/vendor/bin/phpunit', '--',
            '-c', \dirname(__DIR__, 4) . '/configDefaults/generic/phpunit.xml',
            '--coverage-xml', $this->root . self::COVERAGE_XML_DIR,
            '--log-junit', $this->root . '/var/qa/phpunit_logs/phpunit.junit.xml',
        ], $coverage->command);
        self::assertSame(['XDEBUG_MODE' => 'off'], $coverage->env);
    }

    #[Test]
    public function aFullRunReusesThisRunsCoverageAndRunsThePharAtLowPriority(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->project->write('var/qa/infection/log.txt', self::STALE);
        $this->factory->project->write('var/qa/infection/tmp/deep/file', self::STALE);
        $this->factory->processes->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Infection: full run — every source file is mutated (withInfectionFullRun() / infectionDiffBase=full).', $printed);
        self::assertStringContainsString('reusing the coverage produced by the phpunit step this run', $printed);

        $phar = $this->factory->processes->lastSpec();
        self::assertSame([
            ...self::PHP_PREFIX,
            '-f', \dirname(__DIR__, 4) . '/vendor-phar/infection.phar', '--',
            '--coverage=' . $this->root . self::PHPUNIT_LOGS,
            '--skip-initial-tests',
            '--threads=4',
            self::CONFIGURATION_ARG . $this->derivedConfigPath(),
            self::FULL_FLOOR_ARG,
            self::COVERED_FLOOR_ARG,
            self::LOG_ALL,
        ], $phar->command);
        self::assertTrue($phar->lowPriority);
        self::assertTrue($phar->streamOutput);
        self::assertSame($this->root, $phar->cwd);

        self::assertDirectoryExists($this->root . '/var/qa/infection');
        self::assertSame([basename(self::JSON_LOG)], $this->factory->project->files('var/qa/infection'), 'previous infection output is cleared');
        self::assertDirectoryDoesNotExist($this->root . '/var/qa/infection/tmp');
    }

    #[Test]
    public function clearingThePreviousOutputRemovesALinkToADirectoryAndLeavesItsTarget(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->project->write('elsewhere/keep.txt', 'kept');
        $this->factory->project->write('var/qa/infection/log.txt', self::STALE);
        \Safe\symlink($this->root . '/elsewhere', $this->root . '/var/qa/infection/linked');
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertFalse(is_link($this->root . '/var/qa/infection/linked'), 'the link itself is removed');
        self::assertFileExists($this->root . '/elsewhere/keep.txt', 'the directory it points at is not emptied');
    }

    #[Test]
    public function theConfigInfectionRunsWithAlwaysWritesTheJsonLogTheLaneReads(): void
    {
        \Safe\unlink($this->root . '/' . self::PROJECT_CONFIG);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        $generic = \dirname(__DIR__, 4) . '/configDefaults/generic';
        $written = \Safe\file_get_contents($this->derivedConfigPath());
        self::assertStringEndsWith("}\n", $written);
        $derived = \Safe\json_decode($written, true);
        self::assertIsArray($derived);
        // The shipped config reaches the consumer's root from vendor/lts/php-qa-ci/configDefaults/generic;
        // in a checkout fewer than five levels deep that is `/`, so it is joined without its separator.
        $consumer = rtrim(\dirname($generic, 5), '/');
        self::assertSame(
            [
                'text'    => $consumer . '/var/qa/infection/log.txt',
                'summary' => $consumer . '/var/qa/infection/summary-log.txt',
                'debug'   => $consumer . '/var/qa/infection/debug-log.txt',
                'json'    => $this->root . '/' . self::JSON_LOG,
            ],
            $derived['logs'],
            'the shipped logs mean what they meant from the original config, and the JSON log is added',
        );
        self::assertSame(['configDir' => $generic], $derived['phpUnit']);
        self::assertStringNotContainsString('ignored paths', $this->factory->output->fetch(), 'nothing is excluded, so nothing is said about exclusions');
    }

    #[Test]
    public function aProjectsOwnJsonLogIsKeptAndRead(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "logs": {"json": "../build/mutants.json"}}');
        $this->factory->project->write('build/mutants.json', 'left by an earlier run');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, self::NO_TESTS_EXECUTED));

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'the project-declared log is the one read');
        self::assertStringContainsString($this->root . '/build/mutants.json', $this->factory->output->fetch());
    }

    #[Test]
    public function aStaleProjectJsonLogIsRemovedBeforeInfectionRuns(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "logs": {"json": "../build/mutants.json"}}');
        $this->factory->project->write('build/mutants.json', \Safe\json_encode(['killed' => []]));
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed();

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'a log left by an earlier run is no evidence about this one');
    }

    #[Test]
    public function whenNoTestRanForAnyKilledMutantTheLaneCrashesAndNamesTheCause(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, self::NO_TESTS_EXECUTED, self::NO_TESTS_EXECUTED));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'a vacuous MSI is not a score to report');
        self::assertSame('No test ran for any of the 2 mutant(s) Infection counted as killed', $result->summary);
        self::assertStringContainsString('Infection: no test ran for any of the 2 mutant(s) Infection counted as killed, so the scores above are not a measurement.', $printed);
        self::assertStringContainsString("\n           The test suite does not start under Infection", $printed);
        self::assertStringContainsString('every mutant in this run is in code the test bootstrap itself runs', $printed, 'the rarer cause is named too');
        self::assertStringNotContainsString('not the mutants', $printed);
        self::assertStringContainsString(\sprintf("\n           %s/src/Foo.php:7 Plus,%1\$s/src/Foo.php:8 Plus\n", $this->root), $printed);
        self::assertStringContainsString("\n           The test output of the first:\n             PHPUnit 13.4.1", $printed);
        self::assertStringContainsString("\n             No tests executed!\n", $printed);
        self::assertStringContainsString($this->everyMutantLine(), $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    /**
     * One kill made by a test proves the suite starts under Infection, so a
     * mutant that stopped it before any test ran most likely broke the code
     * the bootstrap runs. When the floors hold without it, the verdict does
     * not rest on it, and it is named so it can be looked at.
     */
    #[Test]
    public function aRunMixingRealKillsWithAVacuousOnePassesWithANoticeWhenTheFloorsHoldWithoutIt(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, self::REAL_KILL, self::NO_TESTS_EXECUTED, ...array_fill(0, 8, self::REAL_KILL)));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome, 'without the vacuous kill both scores are 90%, above 74% and 76%');
        self::assertStringContainsString(\sprintf('Infection: 1 of 10 killed mutant(s) stopped the test suite before any test ran, the first %s/src/Foo.php:8 Plus.', $this->root), $printed);
        self::assertStringContainsString('Without them the MSI is 90% (floor 74%) and the covered-code MSI 90% (floor 76%), both still at or above their floors.', $printed);
        self::assertStringContainsString('The other kills ran tests, so the suite starts under Infection: these mutants most likely broke code the test bootstrap runs.', $printed);
        self::assertStringContainsString($this->everyMutantLine(), $printed);
        self::assertStringNotContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    /**
     * A kill no test made is not evidence. When a passing run meets a floor only
     * by counting such kills, the pass is not a measurement either: the suite may
     * start only some of the time, and nothing in the score says so (issue #125).
     */
    #[Test]
    public function aPassThatRestsOnVacuousKillsIsACrashThatNamesThem(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, self::REAL_KILL, self::NO_TESTS_EXECUTED, self::REAL_KILL, self::REAL_KILL));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'without the vacuous kill the covered-code MSI is 75%, below 76%');
        self::assertSame('The MSI floors hold only by counting 1 killed mutant(s) no test ran for', $result->summary);
        self::assertStringContainsString(\sprintf('Infection: 1 of 4 killed mutant(s) stopped the test suite before any test ran, the first %s/src/Foo.php:8 Plus.', $this->root), $printed);
        self::assertStringContainsString('Without them the MSI is 75% (floor 74%) and the covered-code MSI 75% (floor 76%), not both at or above their floors, so the pass rests on kills no test made.', $printed);
        self::assertStringContainsString('the suite starts only some of the time', $printed, 'the cause the score cannot show is named');
        self::assertStringContainsString('code the test bootstrap runs', $printed, 'and so is the other');
        self::assertStringContainsString($this->everyMutantLine(), $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    /** A diff run holds both scores to the diff floor, so that is the floor the kills are judged against. */
    #[Test]
    public function aDiffRunJudgesVacuousKillsAgainstTheDiffFloor(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', 'src/Changed.php']))
            ->willRun($this->infection(0, self::NO_TESTS_EXECUTED, ...array_fill(0, 4, self::REAL_KILL)))
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder(['infectionDiffCoveredMsi' => '81'])));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, '80% without the vacuous kill is above the full floors, but below the diff floor of 81%');
        self::assertStringContainsString('the MSI is 80% (floor 81%) and the covered-code MSI 80% (floor 81%), not both', $printed);
    }

    /** The stats are what the scores without the vacuous kills are worked out from; a log without them cannot be judged. */
    #[Test]
    public function aMixedRunWhoseLogHasNoStatsCannotBeJudged(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun(function (ProcessSpecDto $spec): ProcessResultDto {
            $this->factory->project->write(self::JSON_LOG, \Safe\json_encode([
                'stats'  => ['killedCount' => 2],
                'killed' => [
                    $this->killed(7, self::REAL_KILL),
                    $this->killed(8, self::NO_TESTS_EXECUTED),
                ],
            ]));

            return new ProcessResultDto(0, '', '');
        });

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('the Infection JSON log could not be read', $result->summary);
        self::assertStringContainsString('the Infection JSON log has no "stats" to work out the scores without the kills no test ran for', $printed);
    }

    /**
     * Each score is held to its own floor. With 2 of 10 mutants uncovered the
     * two scores differ: without the vacuous kill the MSI is 70% (7 of 10) and
     * the covered-code MSI 87.5% (7 of 8), which meet floors of 70% and 80%
     * but would not meet them the other way round.
     */
    #[Test]
    public function eachScoreWithoutTheVacuousKillsIsHeldToItsOwnFloor(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun(function (ProcessSpecDto $spec): ProcessResultDto {
            $this->factory->project->write(self::JSON_LOG, \Safe\json_encode([
                'stats'  => [
                    'totalMutantsCount'           => 10,
                    'killedCount'                 => 8,
                    'killedByStaticAnalysisCount' => 0,
                    'notCoveredCount'             => 2,
                    'errorCount'                  => 0,
                    'syntaxErrorCount'            => 0,
                    'skippedCount'                => 0,
                    'ignoredCount'                => 0,
                    'timeOutCount'                => 0,
                    'msi'                         => 80.0,
                    'coveredCodeMsi'              => 100.0,
                ],
                'killed' => array_map(fn (int $line): array => $this->killed($line, 7 === $line ? self::NO_TESTS_EXECUTED : self::REAL_KILL), range(7, 14)),
            ]));

            return new ProcessResultDto(0, '', '');
        });

        $result  = $this->tool()->run($this->context($this->factory->builder(env: [...self::FLOORS, 'mutationScoreIndicator' => '70', 'coveredCodeMSI' => '80'])));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Without them the MSI is 70% (floor 70%) and the covered-code MSI 87.5% (floor 80%), both still at or above their floors.', $printed);
    }

    #[Test]
    public function aMixedRunBelowTheFloorIsAFailureNotACrash(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(1, self::NO_TESTS_EXECUTED, self::REAL_KILL, self::NO_TESTS_EXECUTED));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome, 'the score is a measurement, so it is reported');
        self::assertSame('Infection failed (exit 1)', $result->summary);
        self::assertStringContainsString(\sprintf('Infection: 2 of 3 killed mutant(s) stopped the test suite before any test ran, the first %s/src/Foo.php:7 Plus.', $this->root), $printed);
        self::assertStringContainsString($this->everyMutantLine(), $printed, 'the failure still points at the test output of the kills no test made');
    }

    #[Test]
    public function aRunWithNoKilledMutantHasNothingToJudge(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun(function (ProcessSpecDto $spec): ProcessResultDto {
            $this->factory->project->write(self::JSON_LOG, \Safe\json_encode(['stats' => ['killedCount' => 0], 'escaped' => [], 'killed' => []]));

            return new ProcessResultDto(0, '', '');
        });

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringNotContainsString('no test ran', $printed);
        self::assertStringNotContainsString('before any test ran', $printed);
    }

    #[Test]
    public function manyVacuousKillsAreSummarisedAfterTheFirstTen(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, ...array_fill(0, 12, self::NO_TESTS_EXECUTED)));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame('No test ran for any of the 12 mutant(s) Infection counted as killed', $result->summary);
        self::assertSame(10, substr_count($printed, 'src/Foo.php:'));
        self::assertStringContainsString('src/Foo.php:16 Plus and 2 more', $printed);
        self::assertSame(1, substr_count($printed, 'Bootstrapping of extension X failed'), 'one output is shown, not twelve');
    }

    #[Test]
    public function tenVacuousKillsAreAllNamedWithNothingMore(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, ...array_fill(0, 10, self::NO_TESTS_EXECUTED)));

        $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertStringContainsString("src/Foo.php:16 Plus\n", $printed);
        self::assertStringNotContainsString(' more', $printed);
    }

    #[Test]
    public function anEmptyLogsObjectGetsTheJsonLog(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "logs": {}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('"logs": {' . "\n" . '        "json": ', \Safe\file_get_contents($this->derivedConfigPath()));
    }

    #[Test]
    public function aFloorBreachWithVacuousKillsCrashesRatherThanReportingTheScore(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(1, self::NO_TESTS_EXECUTED, self::NO_TESTS_EXECUTED, self::NO_TESTS_EXECUTED));

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('No test ran for any of the 3 mutant(s) Infection counted as killed', $result->summary);
    }

    /** Infection writes a log to a php:// stream rather than a file, so the copy keeps it as written. */
    #[Test]
    public function aPhpStreamLogTargetReachesInfectionUnchanged(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "logs": {"text": "php://stderr", "summary": "php://stdout"}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        $derived = \Safe\json_decode(\Safe\file_get_contents($this->derivedConfigPath()), true);
        self::assertIsArray($derived);
        self::assertSame(['text' => 'php://stderr', 'summary' => 'php://stdout', 'json' => $this->root . '/' . self::JSON_LOG], $derived['logs'] ?? null);
    }

    /**
     * The lane cannot read a JSON log back from a stream, and Infection's
     * logs.json takes one target, so the lane's own file takes its place and
     * the run says so.
     */
    #[Test]
    public function aJsonLogSentToAPhpStreamIsReplacedByTheFileTheLaneReads(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "logs": {"json": "php://stdout"}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection(0, self::NO_TESTS_EXECUTED));

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        $derived = \Safe\json_decode(\Safe\file_get_contents($this->derivedConfigPath()), true);
        self::assertIsArray($derived);
        self::assertSame(['json' => $this->root . '/' . self::JSON_LOG], $derived['logs'] ?? null);
        self::assertStringContainsString(\sprintf('Infection: logs.json in %s/%s is php://stdout, which the lane cannot read back, so this run writes the JSON log to %s/%s instead.', $this->root, self::PROJECT_CONFIG, $this->root, self::JSON_LOG), $printed);
        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'the kills are still judged, from the file');
    }

    #[Test]
    public function aPassingRunThatWroteNoJsonLogCrashes(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed();

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'an unverifiable pass is not a pass');
        self::assertStringContainsString('wrote no JSON log at ' . $this->root . '/' . self::JSON_LOG, $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function anInfectionJsonThatCannotBeOpenedCrashesNamingIt(): void
    {
        $paths      = $this->factory->paths();
        $unopenable = new ProjectPathsDto(
            projectRoot: $paths->projectRoot,
            libraryRoot: $paths->libraryRoot,
            binDir: $paths->binDir,
            srcDir: $paths->srcDir,
            testsDir: $paths->testsDir,
            projectConfigDir: UnopenableStreamWrapper::SCHEME . '://config',
            varDir: $paths->varDir,
            cacheDir: $paths->cacheDir,
            pharDir: $paths->pharDir,
            configDefaultsDir: $paths->configDefaultsDir,
        );

        UnopenableStreamWrapper::register();
        // The failed open warns before Safe throws; the warning is expected here.
        \Safe\set_error_handler(static fn (int $level, string $message): bool => str_contains($message, UnopenableStreamWrapper::SCHEME), \E_WARNING);

        try {
            $result = $this->tool()->run($this->context($this->factory->builder(paths: $unopenable)));
        } finally {
            restore_error_handler();
            UnopenableStreamWrapper::unregister();
        }

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('infection.json could not be read', $result->summary);
        self::assertStringContainsString(UnopenableStreamWrapper::SCHEME . '://config/infection.json could not be opened', $this->factory->output->fetch());
        self::assertSame([], $this->factory->processes->specs, 'nothing runs without its config');
    }

    #[Test]
    public function aJsonLogThatCannotBeReadCrashes(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun(function (ProcessSpecDto $spec): ProcessResultDto {
            $this->factory->project->write(self::JSON_LOG, '{"killed": ');

            return new ProcessResultDto(0, '', '');
        });

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertStringContainsString('could not be read', $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function aSingleToolRunGeneratesFreshCoverageWithXdebug(): void
    {
        $this->factory->project->write('var/qa/phpunit_logs/coverage-xml/stale.xml', self::MINIMAL_XML);
        $this->factory->processes->willSucceed('OK (3 tests)')->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS, singleTool: self::INFECTION)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('generating fresh coverage (Xdebug)', $printed);
        self::assertFileDoesNotExist($this->root . '/var/qa/phpunit_logs/coverage-xml/stale.xml', 'stale coverage is removed before regeneration');
        self::assertDirectoryDoesNotExist($this->root . self::COVERAGE_XML_DIR, 'the directory goes too, so PHPUnit writes it afresh');

        $coverage = $this->factory->processes->specs[0];
        self::assertSame([
            ...self::PHP_PREFIX, '-f', $this->root . '/vendor/bin/phpunit', '--',
            '-c', \dirname(__DIR__, 4) . '/configDefaults/generic/phpunit.xml',
            '--coverage-xml', $this->root . self::COVERAGE_XML_DIR,
            '--log-junit', $this->root . '/var/qa/phpunit_logs/phpunit.junit.xml',
        ], $coverage->command);
        self::assertSame(['XDEBUG_MODE' => 'coverage'], $coverage->env);
        self::assertCount(2, $this->factory->processes->specs);
    }

    #[Test]
    public function aFullRunWithNoCoverageOnDiskGeneratesIt(): void
    {
        $this->factory->processes->willSucceed()->willRun($this->infection());
        $previous = umask(0o022);

        try {
            $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        } finally {
            umask($previous);
        }

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(
            "Infection: generating fresh coverage (Xdebug) before mutation testing.\n"
            . "           (this also proves the suite is green, which lets Infection skip its initial run)\n",
            $this->factory->output->fetch(),
        );
        self::assertSame(0o755, \Safe\fileperms($this->root . self::PHPUNIT_LOGS) & 0o7777, 'the logs directory is created, full permissions less the umask');
    }

    #[Test]
    public function anEmptyCoverageDirectoryIsNotReusedButRegenerated(): void
    {
        $this->factory->project->mkdir('var/qa/phpunit_logs/coverage-xml');
        $this->factory->processes->willSucceed()->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('generating fresh coverage (Xdebug)', $printed);
        self::assertStringNotContainsString('reusing the coverage', $printed);
        self::assertCount(2, $this->factory->processes->specs, 'a coverage run, then Infection');
    }

    /** The pull-request target comes from the environment the lane was given, not the process's own. */
    #[Test]
    public function aPullRequestTargetInTheGivenEnvironmentChoosesTheBase(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willFail(1)->willFail(1)->willRun($this->infection());
        $this->probe = new FakeIncludedFilesProbe(['/project/vendor/autoload.php']);
        $tool        = new InfectionTool(environment: new EnvironmentReader(['GITHUB_BASE_REF' => 'release-train']), includedFiles: $this->probe);

        $result = $tool->run($this->context($this->factory->builder(env: self::AUTO)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('neither origin/release-train nor release-train is in this clone', $this->factory->output->fetch());
    }

    #[Test]
    public function aConfigurationFileChangedBothInHistoryAndOnDiskIsNamedOnce(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(' M ' . self::PROJECT_CONFIG . "\0")
            ->willSucceed(self::NO_PREFIX)
            ->willSucceed($this->nameStatus(['M', self::PROJECT_CONFIG]))
            ->willRun($this->infection())
        ;

        $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));

        self::assertStringContainsString('configuration every mutant depends on (qaConfig/infection.json), which', $this->factory->output->fetch());
    }

    #[Test]
    public function aFailingCoverageRunFailsTheLaneBeforeInfectionRuns(): void
    {
        $this->factory->processes->willFail(1, 'FAILURES!');

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS, singleTool: self::INFECTION)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertCount(1, $this->factory->processes->specs);
        self::assertStringContainsString('coverage generation FAILED (phpunit exit 1) — the test suite is not green', $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function anEscapedMutantFloorBreachIsFailedWithTheIdentifier(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willFail(1, 'MSI 50% is less than min MSI 74%');

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('Infection failed (exit 1)', $result->summary);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function diffModeRefusesADirtyWorkingTree(): void
    {
        $this->factory->processes->willSucceed("?? src/Dirty.php\0")->willSucceed(self::NO_PREFIX);

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome, 'a dirty src/tests tree must REFUSE the diff lane');
        self::assertCount(2, $this->factory->processes->specs, 'only the status and its path prefix run before the refusal');
        self::assertSame(['git', 'status', '--porcelain=v1', '-z', '--untracked-files=all', '--', ...$this->pathspecs()], $this->factory->processes->specs[0]->command);
        self::assertFalse($this->factory->processes->specs[0]->streamOutput);
        self::assertSame('Infection diff mode refused: dirty src/tests tree', $result->summary);
        self::assertStringEndsWith(
            "Infection: diff mode REFUSED — uncommitted changes under the source, tests or configuration paths:\n"
            . "           src/Dirty.php\n"
            . "           A dirty-tree diff run can silently under-report (mutants for the uncommitted\n"
            . "           code may never be generated), producing a false green. Commit the work first\n"
            . "           (a WIP commit is fine), then re-run the diff lane against the committed state.\n"
            . self::IDENTIFIER_FOOTER,
            $printed,
        );
    }

    /**
     * `git status -z` names a rename or a copy by its new path and then its old one; the old
     * path is skipped whichever column holds the R or C. A record too short to hold a path is
     * passed over without ending the list, and a one-character path is still a path.
     */
    #[Test]
    public function theRefusalNamesARenameByItsNewPathOnlyAndSkipsARecordTooShortToHoldAPath(): void
    {
        $this->factory->processes
            ->willSucceed("R  src/New.php\0src/Old.php\0 R src/Moved.php\0src/Was.php\0C  src/Copy.php\0src/Original.php\0\0?? x\0")
            ->willSucceed(self::NO_PREFIX)
        ;

        $this->tool()->run($this->context($this->diffBuilder()));

        self::assertStringContainsString("REFUSED — uncommitted changes under the source, tests or configuration paths:\n           src/New.php,src/Moved.php,src/Copy.php,x\n", $this->factory->output->fetch());
    }

    #[Test]
    public function diffModeFailsWhenGitStatusItselfFails(): void
    {
        $this->factory->processes->willFail(128, 'fatal: not a git repository');

        $result = $this->tool()->run($this->context($this->diffBuilder()));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('Infection diff mode: git status failed', $result->summary);
        self::assertStringEndsWith("Infection: diff mode — 'git status' failed; cannot verify the working tree is clean.\n" . self::IDENTIFIER_FOOTER, $this->factory->output->fetch());
    }

    #[Test]
    public function diffModeAcceptsACleanTreeAndScopesToTheCommittedChange(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            ['git', '--no-pager', 'diff', 'origin/main...HEAD', '-z', '-M', '--name-status', '--diff-filter=AMRCD', '--relative', '--', ...$this->pathspecs()],
            $this->factory->processes->specs[1]->command,
            'the filter is computed from committed history (three-dot diff), never the working tree',
        );
        self::assertSame($this->root, $this->factory->processes->specs[1]->cwd);
        self::assertStringContainsString("Infection: diff mode against the configured base 'origin/main' (withInfectionDiffBase / infectionDiffBase), committed history only.", $printed);
        self::assertStringContainsString('mutating 1 file(s): src/Committed.php', $printed);

        $phar = $this->factory->processes->lastSpec();
        self::assertSame([
            '--coverage=' . $this->root . self::PHPUNIT_LOGS,
            '--skip-initial-tests',
            '--threads=4',
            self::CONFIGURATION_ARG . $this->derivedConfigPath(),
            '--with-uncovered',
            '--min-msi=76',
            self::COVERED_FLOOR_ARG,
            '--ignore-msi-with-no-mutations',
            self::LOG_ALL,
            $this->root . '/' . self::COMMITTED_SRC,
        ], \array_slice($phar->command, 8), 'a diff run mutates uncovered code too and holds the MSI to the diff floor');
        self::assertTrue($phar->lowPriority);
    }

    #[Test]
    public function autoModeOnABranchDiffsAgainstTheMergeBaseAndSaysWhichScopeRan(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC], ['A', 'src/Added.php']))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString("Infection: auto diff mode — branch 'feature/x' (default branch answered by origin) against origin/main (merge base abc1234).", $printed);
        self::assertStringContainsString('mutating 2 file(s): src/Committed.php,src/Added.php', $printed);
        self::assertStringStartsWith('git --no-pager diff abc1234...HEAD ', $this->factory->processes->commandLines()[5]);
        self::assertSame([$this->root . '/' . self::COMMITTED_SRC, $this->root . '/src/Added.php'], \array_slice($this->factory->processes->lastSpec()->command, -2));
    }

    #[Test]
    public function autoModeOnTheDefaultBranchRunsInFullAndSaysSo(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed("main\n")->willSucceed(self::ORIGIN_DEFAULT)->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString("Infection: full run — auto diff mode does not apply: on the default branch 'main' (answered by origin).", $printed);
        self::assertContains('--min-msi=74', $this->factory->processes->lastSpec()->command, 'the full run keeps the whole-codebase floors');
        self::assertCount(3, $this->factory->processes->specs, 'two git probes, then the phar: no status or diff');
    }

    #[Test]
    public function autoModeWithNoMergeBaseRunsInFullAndSaysWhy(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::FEATURE_BRANCH)->willSucceed(self::ORIGIN_DEFAULT)->willSucceed(self::RESOLVED)->willFail(1)->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Infection: full run — auto diff mode does not apply: HEAD and origin/main share no merge base', $printed);
        self::assertContains(self::LOG_ALL, $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function autoModeMutatesUncommittedWorkAndNamesItInsteadOfRefusing(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(" M src/Wip.php\0?? src/Fresh.php\0 M src/Committed.php\0")
            ->willSucceed(self::NO_PREFIX)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome, 'local work in progress must not fail the default mode');
        self::assertStringContainsString(
            "Infection: auto diff mode — WARNING: uncommitted edits are in scope and mutated as they are on disk, so this verdict is not reproducible from committed history: src/Wip.php,src/Fresh.php,src/Committed.php\n"
            . "           Commit them (a WIP commit is fine) for a result that matches what CI will see.\n",
            $printed,
        );
        self::assertStringNotContainsString('REFUSED', $printed);
        self::assertSame(
            [$this->root . '/' . self::COMMITTED_SRC, $this->root . '/src/Wip.php', $this->root . '/src/Fresh.php'],
            \array_slice($this->factory->processes->lastSpec()->command, -3),
            'nothing changed locally is left out of the scope',
        );
    }

    #[Test]
    public function aChangedConfigurationFileRunsInFullAndSaysWhy(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', 'qaConfig/phpunit.xml'], ['M', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Infection: full run — the change touches configuration every mutant depends on (qaConfig/phpunit.xml), which a diff run cannot judge.', $printed);
        self::assertContains(self::FULL_FLOOR_ARG, $this->factory->processes->lastSpec()->command, 'the full run keeps the whole-codebase floors');
        self::assertNotContains($this->root . '/' . self::COMMITTED_SRC, $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function anUncommittedInfectionConfigChangeInAutoModeRunsInFull(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(' M ' . self::PROJECT_CONFIG . "\0")
            ->willSucceed(self::NO_PREFIX)
            ->willSucceed('')
            ->willRun($this->infection())
        ;

        $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));

        self::assertStringContainsString('configuration every mutant depends on (qaConfig/infection.json)', $this->factory->output->fetch());
        self::assertContains(self::FULL_FLOOR_ARG, $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function composerFilesAndOtherQaConfigAreNeitherWatchedNorAFullRun(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringNotContainsString('configuration every mutant depends on', $printed);
        foreach ([0, 1] as $probe) {
            $command = $this->factory->processes->specs[$probe]->command;
            foreach (['/composer.json', '/composer.lock', '/qaConfig', '/qaConfig/qa.php', '/qaConfig/phpstan.neon'] as $unwatched) {
                self::assertNotContains($this->root . $unwatched, $command, 'a dependency bump or unrelated QA config must not cost a full mutation run');
            }
        }
    }

    #[Test]
    public function aComposerLockOrQaPhpChangeStaysInDiffModeAndIsNotMentioned(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', 'composer.lock'], ['M', 'qaConfig/qa.php'], ['M', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame([$this->root . '/' . self::COMMITTED_SRC], \array_slice($this->factory->processes->lastSpec()->command, -1), 'a diff run, scoped to the source change alone');
        self::assertStringNotContainsString('composer.lock', $printed);
        self::assertStringNotContainsString('qa.php', $printed);
    }

    #[Test]
    public function theBootstrapThePhpunitXmlNamesForcesAFullRun(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->project->write('qaConfig/phpunit.xml', '<phpunit bootstrap="../tests/support/boot.php"/>');
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', 'tests/support/boot.php']))
            ->willRun($this->infection())
        ;

        $this->tool()->run($this->context($this->diffBuilder()));

        self::assertContains($this->root . '/tests/support/boot.php', $this->factory->processes->specs[0]->command, 'the bootstrap is read from the XML');
        self::assertStringContainsString('configuration every mutant depends on (tests/support/boot.php)', $this->factory->output->fetch());
        self::assertContains(self::FULL_FLOOR_ARG, $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function aCommentOnlyChangeIsNamedAndNotMutated(): void
    {
        $this->factory->project->write(self::COMMITTED_SRC, "<?php\n\n/** Documented. */\nfinal class Committed\n{\n}\n");
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed("<?php\n\nfinal class Committed\n{\n}\n")
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome, 'every change is comment-only, so there is nothing to mutate');
        self::assertSame(
            ['git merge-base origin/main HEAD', 'git show abc1234:./src/Committed.php'],
            \array_slice($this->factory->processes->commandLines(), 2),
            'the base is the merge base the three-dot diff compares against',
        );
        self::assertStringContainsString('Infection: diff mode — comment-only change, not mutated: src/Committed.php', $printed);
        self::assertStringContainsString('there are no new mutants to check. SKIPPING.', $printed);
    }

    #[Test]
    public function aFileWhoseBaseCannotBeReadIsMutated(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->project->write(self::COMMITTED_SRC, "<?php\n\nfinal class Committed\n{\n}\n");
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
            ->willSucceed(self::MERGE_BASE)
            ->willFail(128, 'fatal: path does not exist')
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame([$this->root . '/' . self::COMMITTED_SRC], \array_slice($this->factory->processes->lastSpec()->command, -1), 'doubt about the base means the file is mutated');
        self::assertStringNotContainsString('comment-only', $printed);
    }

    #[Test]
    public function autoModeLeavesAFileDeletedSinceItsCommitOutOfTheScope(): void
    {
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(' D ' . self::COMMITTED_SRC . "\0")
            ->willSucceed(self::NO_PREFIX)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
        ;

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome, 'Infection aborts on a positional path that no longer exists, so it must never be passed one');
        self::assertCount(7, $this->factory->processes->specs, 'no coverage run and no phar');
    }

    #[Test]
    public function autoModeLeavesAStagedFileSinceDeletedFromDiskOutOfTheScope(): void
    {
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed('MD ' . self::COMMITTED_SRC . "\0AD src/Added.php\0")
            ->willSucceed(self::NO_PREFIX)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))
        ;

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome, 'the staged column is not what is on disk: a file removed since it was staged must not reach Infection');
        self::assertCount(7, $this->factory->processes->specs);
    }

    #[Test]
    public function diffModeFailsWhenTheRepositoryPrefixCannotBeRead(): void
    {
        $this->factory->processes->willSucceed(" M src/Wip.php\0")->willFail(128);

        $result = $this->tool()->run($this->context($this->diffBuilder()));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('Infection diff mode: git rev-parse failed', $result->summary);
        self::assertStringEndsWith(
            "Infection: diff mode — 'git rev-parse --show-prefix' failed; cannot place the uncommitted files relative to the project.\n" . self::IDENTIFIER_FOOTER,
            $this->factory->output->fetch(),
        );
        self::assertCount(2, $this->factory->processes->specs);
    }

    #[Test]
    public function inAProjectBelowTheRepositoryRootUncommittedSourceIsStillSource(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::FEATURE_BRANCH)
            ->willSucceed(self::ORIGIN_DEFAULT)
            ->willSucceed(self::RESOLVED)
            ->willSucceed(self::MERGE_BASE)
            ->willSucceed(" M app/src/Wip.php\0")
            ->willSucceed("app/\n")
            ->willSucceed('')
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->factory->builder(env: self::AUTO)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame('git rev-parse --show-prefix', $this->factory->processes->commandLines()[5]);
        self::assertStringContainsString('not reproducible from committed history: src/Wip.php', $printed);
        self::assertStringNotContainsString('full run', $printed, 'git status paths are relative to the repository root, not the project');
        self::assertSame($this->root . '/src/Wip.php', $this->factory->processes->lastSpec()->command[\count($this->factory->processes->lastSpec()->command) - 1]);
    }

    #[Test]
    public function aChangedTestBringsTheSourceItIsNamedAfterIntoScope(): void
    {
        $this->factory->project->write('src/Lane/Tool.php', self::PHP_OPEN);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', 'tests/Small/Lane/ToolTest.php']))->willRun($this->infection());

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Infection: diff mode — src/Lane/Tool.php is in scope because its test tests/Small/Lane/ToolTest.php changed.', $printed);
        self::assertSame([$this->root . '/src/Lane/Tool.php'], \array_slice($this->factory->processes->lastSpec()->command, -1));
    }

    #[Test]
    public function aChangedTestFileNamedAfterNoSourceIsReportedNotPassedQuietly(): void
    {
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', 'tests/Support/Helper.php']));

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertStringContainsString('1 changed test-directory file(s) are named after no source file, so the source they cover is NOT mutated by this run: tests/Support/Helper.php.', $printed);
        self::assertStringContainsString('infectionDiffBase=full', $printed);
    }

    #[Test]
    public function manyUnmappedTestFilesAreSummarisedAfterTheFirstTen(): void
    {
        $records = array_map(static fn (int $n): array => ['M', \sprintf('tests/fixtures/f%02d.json', $n)], range(1, 12));
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(...$records));

        $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertStringContainsString('12 changed test-directory file(s)', $printed);
        self::assertStringContainsString('tests/fixtures/f10.json and 2 more.', $printed);
        self::assertStringNotContainsString('f11.json', $printed);
    }

    #[Test]
    public function anIgnoredSourcePathReachesInfectionThroughADerivedConfig(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}, "tmpDir": "../var/qa/infection/tmp"}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)->withIgnoredPaths(self::LEGACY, 'tests/assets')));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertContains(self::CONFIGURATION_ARG . $this->derivedConfigPath(), $this->factory->processes->lastSpec()->command);
        $qaConfig = ['configDir' => $this->root . '/qaConfig'];
        self::assertSame(
            [
                'source'  => ['directories' => [$this->root . self::SRC_DIR], 'excludes' => ['#^Legacy(?:/|$)#']],
                'tmpDir'  => $this->root . '/var/qa/infection/tmp',
                'phpUnit' => $qaConfig,
                'phpStan' => $qaConfig,
                'mago'    => $qaConfig,
                'logs'    => ['json' => $this->root . '/' . self::JSON_LOG],
            ],
            \Safe\json_decode(\Safe\file_get_contents($this->derivedConfigPath()), true),
            'the configDirs Infection would default to the project config directory are stated, not left to default to var/qa/',
        );
        self::assertStringContainsString('Infection: the ignored paths under its source directories are excluded through ' . $this->derivedConfigPath(), $this->factory->output->fetch());
    }

    #[Test]
    public function anIgnoredPathOutsideTheSourceDirectoriesExcludesNothing(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)->withIgnoredPaths('tests/assets')));

        $derived = \Safe\json_decode(\Safe\file_get_contents($this->derivedConfigPath()), true);
        self::assertIsArray($derived);
        self::assertSame(['directories' => [$this->root . self::SRC_DIR]], $derived['source']);
        self::assertStringNotContainsString('ignored paths', $this->factory->output->fetch());
    }

    #[Test]
    public function whenEverySourceDirectoryIsIgnoredTheLaneSkipsBeforeAnyCoverageIsGenerated(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"]}}');

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS, singleTool: self::INFECTION)->withIgnoredPaths('src')));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame([], $this->factory->processes->specs, 'nothing to mutate, so no coverage run either');
        self::assertStringContainsString('every source directory in', $this->factory->output->fetch());
    }

    #[Test]
    public function anInfectionConfigThatIsNotJsonCrashesTheLane(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": ');

        $result = $this->tool()->run($this->context($this->factory->builder(env: self::FLOORS)->withIgnoredPaths(self::LEGACY)));

        $printed = $this->factory->output->fetch();
        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame([], $this->factory->processes->specs);
        self::assertStringContainsString($this->root . '/' . self::PROJECT_CONFIG, $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    #[Test]
    public function diffModeLeavesOutAChangedFileUnderAnIgnoredPath(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC], ['M', self::LEGACY_OLD]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()->withIgnoredPaths(self::LEGACY)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('mutating 1 file(s): src/Committed.php', $printed);
        $command = $this->factory->processes->lastSpec()->command;
        self::assertSame([$this->root . '/' . self::COMMITTED_SRC], \array_slice($command, -1));
        self::assertNotContains($this->root . '/src/Legacy/Old.php', $command);
    }

    #[Test]
    public function diffModeSkipsWhenEveryChangedFileIsIgnored(): void
    {
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['M', self::LEGACY_OLD]))
        ;

        $result = $this->tool()->run($this->context($this->diffBuilder()->withIgnoredPaths(self::LEGACY)));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertCount(2, $this->factory->processes->specs, 'git status and git diff only: no coverage run');
    }

    /**
     * Issue #270: Infection is handed only files its config excludes, so it collects
     * nothing, exits 0 and writes no JSON log. That is a change outside its scope, not
     * a run that could not be verified, so the lane says so and never starts Infection.
     */
    #[Test]
    public function diffModeSkipsWhenEveryChangedFileIsExcludedByTheConfigAndNamesTheExclude(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::PLUGIN_EXCLUDED_CONFIG);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['A', self::PLUGIN_SRC], ['A', 'src/ComposerPlugin/Other.php']))
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder(singleTool: self::INFECTION)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome, 'nothing in the change is in scope, which is no failure');
        self::assertSame("no changed file is in Infection's source scope", $result->summary);
        self::assertCount(2, $this->factory->processes->specs, 'git status and git diff only: no coverage run and no phar');
        self::assertStringContainsString(
            "Infection: diff mode — 2 changed file(s) are outside the source infection.json gives Infection, so they are not mutated:\n"
            . self::PLUGIN_EXCLUDED_LINE
            . '           src/ComposerPlugin/Other.php (excluded by source.excludes "/ComposerPlugin/")' . "\n"
            . "Infection: diff mode — nothing the change touches is in Infection's source scope; there are no new mutants to check. SKIPPING.\n",
            $printed,
        );
        self::assertStringNotContainsString('mutating', $printed);
        self::assertStringNotContainsString(InfectionTool::IDENTIFIER, $printed, 'a skip is no failure, so no identifier');
    }

    /** A source a changed test brings in is left out like any other when the config excludes it, and not said to be in scope. */
    #[Test]
    public function aSourceAChangedTestNamesIsLeftOutWhenTheConfigExcludesIt(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::PLUGIN_EXCLUDED_CONFIG);
        $this->factory->project->write(self::PLUGIN_SRC, self::PHP_OPEN);
        $this->factory->project->write('src/Lane/Tool.php', self::PHP_OPEN);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['A', 'tests/Small/ComposerPlugin/PluginTest.php'], ['A', 'tests/Small/Lane/ToolTest.php']))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::PLUGIN_EXCLUDED_LINE, $printed);
        self::assertStringContainsString('Infection: diff mode — src/Lane/Tool.php is in scope because its test tests/Small/Lane/ToolTest.php changed.', $printed);
        self::assertStringNotContainsString(self::PLUGIN_SRC . ' is in scope', $printed);
        self::assertSame([$this->root . '/src/Lane/Tool.php'], \array_slice($this->factory->processes->lastSpec()->command, -1));
    }

    /** A changed file under no source directory is as far outside Infection's scope as an excluded one. */
    #[Test]
    public function diffModeNamesAChangedFileUnderNoSourceDirectory(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src/Domain"]}}');
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['A', self::COMMITTED_SRC]));

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertStringContainsString('           ' . self::COMMITTED_SRC . " (under no source directory)\n", $printed);
    }

    /** The guard against a pass nothing verified stays: in-scope files and no log is a crash, as before. */
    #[Test]
    public function aDiffRunOfInScopeFilesThatWritesNoJsonLogStillCrashes(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::PLUGIN_EXCLUDED_CONFIG);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['A', self::COMMITTED_SRC]))->willSucceed();

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('Infection wrote no JSON log to verify its kills', $result->summary);
        self::assertStringContainsString('wrote no JSON log at ' . $this->root . '/' . self::JSON_LOG, $printed);
        self::assertStringNotContainsString('outside the source', $printed);
    }

    /** A change with files on both sides mutates the in-scope ones and names the rest. */
    #[Test]
    public function aMixedDiffMutatesOnlyItsInScopeFilesAndNamesTheExcludedOnes(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::PLUGIN_EXCLUDED_CONFIG);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes
            ->willSucceed(self::GIT_STATUS_CLEAN)
            ->willSucceed($this->nameStatus(['A', self::PLUGIN_SRC], ['A', self::COMMITTED_SRC]))
            ->willRun($this->infection())
        ;

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(
            "Infection: diff mode — 1 changed file(s) are outside the source infection.json gives Infection, so they are not mutated:\n"
            . self::PLUGIN_EXCLUDED_LINE
            . 'Infection: diff mode — mutating 1 file(s): ' . self::COMMITTED_SRC . "\n",
            $printed,
        );
        self::assertSame([$this->root . '/' . self::COMMITTED_SRC], \array_slice($this->factory->processes->lastSpec()->command, -1));
    }

    /** An exclude that does not compile leaves the diff's scope unknowable, so the lane crashes naming it. */
    #[Test]
    public function aDiffRunWithAnExcludeThatIsNotAValidRegexCrashesNamingIt(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"], "excludes": ["/(Legacy/"]}}');
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['A', self::COMMITTED_SRC]));

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('an infection.json source exclude is not a valid regular expression', $result->summary);
        self::assertCount(2, $this->factory->processes->specs);
        self::assertStringContainsString('Infection: source.excludes entry "/(Legacy/" is not a valid regular expression (', $printed);
        self::assertStringEndsWith(InfectionTool::IDENTIFIER . ")\n", $printed);
    }

    #[Test]
    public function anOverriddenDiffFloorReachesInfection(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', 'src/Changed.php']))->willRun($this->infection());

        $this->tool()->run($this->context($this->diffBuilder(['infectionDiffCoveredMsi' => '95'])));

        self::assertContains('--min-covered-msi=95', $this->factory->processes->lastSpec()->command);
        self::assertNotContains(self::COVERED_FLOOR_ARG, $this->factory->processes->lastSpec()->command);
    }

    #[Test]
    public function aShardSettingThatIsNotAShardCrashesBeforeAnythingRuns(): void
    {
        $result = $this->tool(env: ['infectionShard' => '3/2'])->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame([], $this->factory->processes->specs);
        self::assertStringContainsString('infectionShard names shard 3 of 2', $this->factory->output->fetch());
    }

    #[Test]
    public function aShardListsThenRunsWithNoFloorAndReports(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $listing = fn (ProcessSpecDto $spec): ProcessResultDto => $this->infection()($spec);
        $this->factory->processes->willRun($listing);

        // The stand-in's entries carry no id, so the listing is refused: the shard reached it.
        $result = $this->tool(env: ['infectionShard' => self::FIRST_SHARD])->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        $command = $this->factory->processes->lastSpec()->command;
        self::assertContains('--dry-run', $command);
        self::assertNotContains(self::FULL_FLOOR_ARG, $command);
    }

    /** An earlier run's report must not stand in for a shard that now fails. */
    #[Test]
    public function aShardRemovesItsEarlierReportBeforeAnythingCanFail(): void
    {
        $this->factory->project->write('var/qa/infection-shard/shard-1-of-2.json', '{}');
        $this->factory->processes->willFail(1);

        $this->tool(env: ['infectionShard' => self::FIRST_SHARD])->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertFileDoesNotExist($this->root . '/var/qa/infection-shard/shard-1-of-2.json');
    }

    #[Test]
    public function aShardRemovesItsEarlierReportEvenWhenTheLaneSkips(): void
    {
        $this->factory->project->write('var/qa/infection-shard/shard-1-of-2.json', '{}');

        $this->tool(env: ['infectionShard' => self::FIRST_SHARD])->run($this->context($this->factory->builder(coverageDriver: CoverageDriverEnum::None)));

        self::assertFileDoesNotExist($this->root . '/var/qa/infection-shard/shard-1-of-2.json');
    }

    #[Test]
    public function aShardWithNothingToMutateStillReports(): void
    {
        $this->factory->processes->willSucceed('')->willSucceed('');

        $result = $this->tool(env: ['infectionShard' => '2/2'])->run($this->context($this->diffBuilder()));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertFileExists($this->root . '/var/qa/infection-shard/shard-2-of-2.json');
    }

    #[Test]
    public function anEmptyDiffSkips(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', 'src/README.md'], ['D', 'src/Gone.php']));

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertCount(2, $this->factory->processes->specs);
        self::assertStringEndsWith(
            "no PHP source change, and no changed test named after a source file, against 'origin/main'; there are no new mutants to check. SKIPPING.\n"
            . "           Nothing to mutate, so no coverage run is started.\n",
            $printed,
        );
        self::assertStringNotContainsString('full run', $printed, 'only a change with nothing mutable skips; a configuration change runs in full');
        self::assertStringNotContainsString('named after no source file', $printed, 'with no unmapped test there is nothing to report');
    }

    #[Test]
    public function anEmptyDiffSkipsBeforeAnyCoverageIsGenerated(): void
    {
        $this->factory->processes->willSucceed('')->willSucceed('')->willSucceed('');

        $result  = $this->tool()->run($this->context($this->diffBuilder(singleTool: self::INFECTION)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame(
            [
                'git status --porcelain=v1 -z --untracked-files=all -- ' . implode(' ', $this->pathspecs()),
                'git --no-pager diff origin/main...HEAD -z -M --name-status --diff-filter=AMRCD --relative -- ' . implode(' ', $this->pathspecs()),
            ],
            $this->factory->processes->commandLines(),
            'with nothing to mutate, the lane must not spend a coverage run first',
        );
        self::assertStringNotContainsString('generating fresh coverage', $printed);
        self::assertStringContainsString('there are no new mutants to check. SKIPPING.', $printed);
    }

    #[Test]
    public function aFailingGitDiffFailsTheLane(): void
    {
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed('')->willFail(128, 'fatal: bad revision');

        $result  = $this->tool()->run($this->context($this->diffBuilder()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString("'git diff' against base 'origin/main' failed (exit 128)", $printed);
        self::assertStringContainsString("'git fetch origin' first", $printed);
        self::assertStringContainsString(InfectionTool::IDENTIFIER, $printed);
    }

    /**
     * Issue #155: PHPUnit loads the autoloader, and so every autoload `files` entry, before
     * Infection's bootstrap turns on the include interceptor that swaps in a mutant. A source
     * file loaded by then is never mutated, so the lane stops before coverage is paid for.
     */
    #[Test]
    public function aFileItMutatesThatIsLoadedBeforeTheBootstrapCrashesTheLaneBeforeCoverage(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $preloaded = $this->sourceFile('src/Process/Tree.php');

        $result  = $this->tool([$this->root . '/vendor/autoload.php', $preloaded])->run($this->context($this->factory->builder(env: self::FLOORS, singleTool: self::INFECTION)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome, 'its mutants escape whatever the tests assert, so the score would not be a measurement');
        self::assertSame('1 file(s) Infection mutates are loaded before it can swap them for mutants', $result->summary);
        self::assertSame([$this->root . '/vendor/autoload.php'], $this->probe->asked, "the project's autoloader is the one PHPUnit loads");
        self::assertSame([], $this->factory->processes->specs, 'no coverage run and no phar');
        self::assertStringContainsString(
            "Infection: 1 file(s) it would mutate are already loaded when PHPUnit's bootstrap starts, so none of their mutants can be killed:\n"
            . '           ' . $preloaded . "\n"
            . "           PHPUnit loads Composer's autoloader before any bootstrap, and Composer runs every autoload \"files\" entry then.\n"
            . "           Infection swaps a file for its mutant only when the file is included after its own bootstrap starts, so these\n"
            . "           keep their original code in every mutant run: each of their mutants escapes whatever the tests assert.\n"
            . "           Load nothing Infection mutates from an autoload or autoload-dev \"files\" entry in composer.json, directly or\n"
            . "           through a class it uses, as docs/tools/infection.md describes.\n",
            $printed,
        );
        self::assertStringEndsWith(InfectionTool::IDENTIFIER . ")\n", $printed);
    }

    #[Test]
    public function manyPreloadedFilesAreSummarisedAfterTheFirstTen(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $files = array_map(fn (int $n): string => $this->sourceFile(\sprintf('src/F%02d.php', $n)), range(1, 12));

        $result  = $this->tool($files)->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame('12 file(s) Infection mutates are loaded before it can swap them for mutants', $result->summary);
        self::assertStringContainsString($files[9] . "\n           and 2 more\n", $printed);
        self::assertStringNotContainsString($files[10], $printed);
    }

    /** Exactly ten are all named, with nothing summarised. */
    #[Test]
    public function tenPreloadedFilesAreAllNamed(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $files = array_map(fn (int $n): string => $this->sourceFile(\sprintf('src/F%02d.php', $n)), range(1, 10));

        $this->tool($files)->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertStringContainsString($files[9] . "\n", $printed);
        self::assertStringNotContainsString(' more', $printed);
    }

    /** A probe that cannot say is no answer, and a pass without one would rest on nothing. */
    #[Test]
    public function anAutoloaderThatCannotBeLoadedCrashesTheLaneWithWhatPhpSaid(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);

        $result  = $this->tool("it ended with exit 255:\nPHP Fatal error:  Failed opening required")->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('the autoloader could not be loaded as PHPUnit loads it', $result->summary);
        self::assertSame([], $this->factory->processes->specs);
        self::assertStringContainsString(\sprintf("Infection: loading %s/vendor/autoload.php as PHPUnit's runner loads it, to check that no file Infection mutates is loaded before Infection can swap it for a mutant, failed: it ended with exit 255:\n           PHP Fatal error:  Failed opening required\n", $this->root), $printed);
        self::assertStringContainsString("\n           PHPUnit loads that autoloader before every test, so no mutant run can start until it loads.\n", $printed);
        self::assertStringEndsWith(InfectionTool::IDENTIFIER . ")\n", $printed);
    }

    /** Only the files Infection mutates count: an excluded one is never swapped in, so it is not reported. */
    #[Test]
    public function aPreloadedFileTheConfigExcludesIsNotReported(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"], "excludes": ["Legacy"]}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool([$this->sourceFile(self::LEGACY_OLD)])->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    /** An exclude that is not a string is no pattern; the strings beside it still exclude. */
    #[Test]
    public function anExcludeThatIsNotAStringIsPassedOver(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"], "excludes": [1, "Legacy"]}}');
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool([$this->sourceFile(self::LEGACY_OLD)])->run($this->context($this->factory->builder(env: self::FLOORS)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    /** The excludes are read from the config Infection runs with, so an ignored path counts as excluded. */
    #[Test]
    public function aPreloadedFileUnderAnIgnoredPathIsNotReported(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willRun($this->infection());

        $result = $this->tool([$this->sourceFile(self::LEGACY_OLD)])->run($this->context($this->factory->builder(env: self::FLOORS)->withIgnoredPaths(self::LEGACY)));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function anExcludeThatIsNotAValidRegexCrashesTheLaneNamingIt(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, '{"source": {"directories": ["../src"], "excludes": ["/(Legacy/"]}}');

        $result  = $this->tool([$this->sourceFile(self::LEGACY_OLD)])->run($this->context($this->factory->builder(env: self::FLOORS)));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertSame('an infection.json source exclude is not a valid regular expression', $result->summary);
        self::assertStringContainsString('Infection: source.excludes entry "/(Legacy/" is not a valid regular expression (', $printed);
        self::assertStringContainsString("), so what Infection mutates cannot be worked out.\n", $printed);
        self::assertStringEndsWith(InfectionTool::IDENTIFIER . ")\n", $printed);
    }

    /** A diff run mutates only its changed files, so a preloaded file outside them costs it nothing. */
    #[Test]
    public function aDiffRunIsHeldOnlyToTheFilesItMutates(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $this->sourceFile(self::COMMITTED_SRC);
        $this->factory->project->write(self::COVERAGE_XML_INDEX_XML, self::MINIMAL_XML);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))->willSucceed(self::MERGE_BASE)->willFail(128)->willRun($this->infection());

        $result = $this->tool([$this->sourceFile('src/Other.php')])->run($this->context($this->diffBuilder()));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function aDiffRunWhoseChangedFileIsPreloadedCrashes(): void
    {
        $this->factory->project->write(self::PROJECT_CONFIG, self::SRC_CONFIG);
        $committed = $this->sourceFile(self::COMMITTED_SRC);
        $this->factory->processes->willSucceed(self::GIT_STATUS_CLEAN)->willSucceed($this->nameStatus(['M', self::COMMITTED_SRC]))->willSucceed(self::MERGE_BASE)->willFail(128);

        $result = $this->tool([$committed])->run($this->context($this->diffBuilder()));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertCount(4, $this->factory->processes->specs, 'git status, git diff and the comment-only probes only: no coverage run');
    }

    #[Test]
    public function nameAndIdentifierAreStable(): void
    {
        $tool = new InfectionTool();

        self::assertSame(self::INFECTION, $tool->name());
        self::assertSame('phpqaci.infection', $tool->identifier());
    }

    /**
     * Infection exiting $exitCode after writing the JSON log the config it was
     * handed asks for, one killed mutant per output (one real kill by default),
     * with the stats Infection writes for that run: every mutant covered,
     * tested and killed. A config with no JSON log gets none written.
     *
     * @return Closure(ProcessSpecDto): ProcessResultDto
     */
    private function infection(int $exitCode = 0, string ...$killedOutputs): Closure
    {
        $killedOutputs = [] === $killedOutputs ? [self::REAL_KILL] : array_values($killedOutputs);
        $stats         = [
            'totalMutantsCount'            => \count($killedOutputs),
            'killedCount'                  => \count($killedOutputs),
            'killedByStaticAnalysisCount'  => 0,
            'notCoveredCount'              => 0,
            'escapedCount'                 => 0,
            'errorCount'                   => 0,
            'syntaxErrorCount'             => 0,
            'skippedCount'                 => 0,
            'ignoredCount'                 => 0,
            'timeOutCount'                 => 0,
            'msi'                          => 100.0,
            'mutationCodeCoverage'         => 100,
            'coveredCodeMsi'               => 100.0,
        ];

        return function (ProcessSpecDto $spec) use ($exitCode, $killedOutputs, $stats): ProcessResultDto {
            $configArgs = array_values(array_filter($spec->command, static fn (string $arg): bool => str_starts_with($arg, self::CONFIGURATION_ARG)));
            self::assertCount(1, $configArgs);
            $config = \Safe\json_decode(\Safe\file_get_contents(substr($configArgs[0], \strlen(self::CONFIGURATION_ARG))), true);
            $log    = \is_array($config) && \is_array($config['logs'] ?? null) ? ($config['logs']['json'] ?? null) : null;
            if (\is_string($log)) {
                if (!is_dir(\dirname($log))) {
                    \Safe\mkdir(\dirname($log), 0o777, true);
                }

                \Safe\file_put_contents($log, \Safe\json_encode([
                    'stats'  => $stats,
                    'killed' => array_map(fn (int $index, string $output): array => $this->killed(7 + $index, $output), array_keys($killedOutputs), $killedOutputs),
                ]));
            }

            return new ProcessResultDto($exitCode, 'Infection ran', 'Infection ran');
        };
    }

    /** @return array<string, mixed> a killed mutant at src/Foo.php:$line as Infection's JSON log holds it */
    private function killed(int $line, string $output): array
    {
        return [
            'mutator'       => ['mutatorName' => 'Plus', 'originalFilePath' => $this->root . '/src/Foo.php', 'originalStartLine' => $line],
            'diff'          => '',
            'processOutput' => $output,
        ];
    }

    /** The line that points at the JSON log, which holds every judged mutant's output. */
    private function everyMutantLine(): string
    {
        return "\n           Every mutant, with its test output: " . $this->root . '/' . self::JSON_LOG . "\n";
    }

    /** A source file written under the fixture project, by the real path PHP would record it under. */
    private function sourceFile(string $relative): string
    {
        $this->factory->project->write($relative, "<?php\n");

        return \Safe\realpath($this->root . '/' . $relative);
    }

    /** The infection.json the lane hands Infection, always the copy under var/qa/. */
    private function derivedConfigPath(): string
    {
        return $this->root . '/var/qa/' . InfectionTool::DERIVED_CONFIG;
    }

    /**
     * An environment-free lane, so a GITHUB_BASE_REF in the test runner's own environment cannot steer it.
     * Its autoloader probe answers $included (by default only a vendor file) without running anything.
     *
     * @param list<string>|string   $included
     * @param array<string, string> $env
     */
    private function tool(array|string $included = ['/project/vendor/autoload.php'], array $env = []): InfectionTool
    {
        $this->probe = new FakeIncludedFilesProbe($included);

        return new InfectionTool(environment: new EnvironmentReader($env), includedFiles: $this->probe);
    }

    /**
     * What the lane's git status and git diff are restricted to: the source and tests, then the
     * full-run triggers. The resolved configs are the shipped defaults, outside this project.
     *
     * @return list<string>
     */
    private function pathspecs(): array
    {
        return [
            $this->root . self::SRC_DIR,
            $this->root . self::TESTS_DIR,
            ...array_map(fn (string $name): string => $this->root . '/qaConfig/' . $name, [...InfectionFullRunTriggers::INFECTION_CONFIG_NAMES, ...InfectionFullRunTriggers::PHPUNIT_CONFIG_NAMES]),
        ];
    }

    /** @param list<string> ...$records `git diff -z --name-status` output for the given records */
    private function nameStatus(array ...$records): string
    {
        return implode('', array_map(static fn (array $record): string => implode("\0", $record) . "\0", $records));
    }

    /** @param array<string, string> $extraEnv */
    private function diffBuilder(array $extraEnv = [], ?string $singleTool = null): QaConfigBuilder
    {
        return $this->factory->builder(env: [...self::FLOORS, 'infectionDiffBase' => 'origin/main', ...$extraEnv], singleTool: $singleTool);
    }

    private function context(QaConfigBuilder $builder): ToolContext
    {
        return $this->factory->context($builder->build());
    }
}
