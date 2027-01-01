<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\ComposerGlobalConfig;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\CooldownPolicyChecker;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\CooldownReport;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\RedundantSuggestDetector;
use LTS\PHPQA\Pipeline\Lane\ComposerChecksTool;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use LTS\PHPQA\Tests\Support\FixedProjectFiles;
use LTS\PHPQA\Tests\Support\MutableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ComposerChecksTool::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecks\NestedManifestSelector::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecks\AuditIgnoreExpiryChecker::class)]
#[UsesClass(ComposerGlobalConfig::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecks\Dto\AuditIgnoreReportDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\GitProjectFiles::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Git\GitRepository::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\IgnoredPaths::class)]
#[UsesClass(CooldownPolicyChecker::class)]
#[UsesClass(CooldownReport::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\ComposerChecks\LockedLinks::class)]
#[UsesClass(RedundantSuggestDetector::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\ReadOnlyGuidance::class)]
#[UsesClass(\LTS\PHPQA\Helper::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lock\SystemClock::class)]
#[Small]
final class ComposerChecksToolCooldownTest extends TestCase
{
    private const string COMPOSER = '/opt/fixture/bin/composer';

    private const string MODERN = 'Composer version 2.11.1 2026-10-30 14:52:10';

    private const string REASON = 'our own packages are released by us, not by a stranger';

    private const string OVERRIDE = 'SECURITY CVE-2026-1234: fixed in 1.2.3; PR https://example.com/acme/app/pull/7; remove after 2026-11-20';

    private const string OVERRIDDEN = 'thirdparty/lib';

    private const string LINKING_LOCK = '{"packages": [{"name": "thirdparty/lib", "require": {"thirdparty/needed": "^1"}}]}';

    private const string UNREADABLE = 'composer.json could not be read';

    private const string REPORT_ONLY = 'Report-only';

    private const string COMPOSER_JSON = '/composer.json';

    private const string NO_COOLDOWN = 'no cooldown configured';

    private const string ROOT_MANIFEST = 'composer.json';

    private const string TOOL_MANIFEST = 'tools/a/composer.json';

    private const string SECOND_TOOL_MANIFEST = 'tools/b/composer.json';

    private const string FIXTURE_MANIFEST = 'tests/assets/p/composer.json';

    private const string NESTED_NAME = 'acme/tool';

    private const string REPORT_ONLY_NOTE = 'Report-only: these findings do not fail the lane.';

    private const string NESTED_HEADING = 'Nested composer.json files';

    private const string ROOT_IN_PLACE = 'Composer cooldown policy is in place for the root composer.json.';

    private const string ENFORCED_ONE = '1 Composer cooldown finding(s)';

    private const string ENFORCED_TWO = '2 Composer cooldown finding(s)';

    private const string NESTED_UNLISTED = "Nested composer.json files could not be checked: git could not list the project's files (the project is not a git work tree, or git failed), and the cooldown policy is enforced, so they cannot be shown to be protected. Run the lane from a git checkout, or say why the project is exempt with withoutComposerCooldownCheck('<reason>').";

    private const int NOVEMBER_SECOND = 1_793_620_800;

    private const int NOVEMBER_TWENTY_FIRST = 1_795_262_400;

    private ContextFactory $factory;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function aCorrectCooldownPrintsThatItIsInPlaceAndPasses(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $result  = $this->runLane();
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString("\n\nChecking Composer Cooldown Policy\n---------------------\n\n", $printed);
        self::assertStringContainsString(self::ROOT_IN_PLACE, $printed);
        self::assertStringNotContainsString(self::REPORT_ONLY, $printed);
    }

    #[Test]
    public function theInstalledComposerIsAskedItsVersionWithoutStreamingTheAnswer(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $this->runLane();

        $probe = $this->factory->processes->specs[1];
        self::assertSame(['--version', '--no-ansi'], \array_slice($probe->command, 8));
        self::assertFalse($probe->streamOutput);
        self::assertSame($this->factory->project->path, $probe->cwd);
    }

    #[Test]
    public function aProjectWithNoPolicyIsReportedButPassesWhenReportOnly(): void
    {
        $this->queue(self::MODERN);

        $result  = $this->runLane();
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Composer cooldown policy has 1 finding(s):', $printed);
        self::assertStringContainsString(self::NO_COOLDOWN, $printed);
        self::assertStringContainsString(self::REPORT_ONLY_NOTE, $printed);
        self::assertStringContainsString('withComposerCooldownEnforced(true)', $printed);
        self::assertStringContainsString('enforceComposerCooldown=1', $printed);
        self::assertStringNotContainsString(ComposerChecksTool::IDENTIFIER, $printed);
        self::assertCount(5, $this->factory->processes->specs, 'every later step still runs');
    }

    #[Test]
    public function enforcementTurnsTheSameFindingsIntoAFailureAfterTheLaterStepsRan(): void
    {
        $this->queue(self::MODERN);

        $result  = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('1 Composer cooldown finding(s)', $result->summary);
        self::assertStringContainsString(self::NO_COOLDOWN, $printed);
        self::assertStringNotContainsString(self::REPORT_ONLY, $printed);
        self::assertStringContainsString(ComposerChecksTool::IDENTIFIER, $printed);
        self::assertCount(5, $this->factory->processes->specs, 'the later steps ran and could report too');
    }

    #[Test]
    public function theEnvironmentEnforcesToo(): void
    {
        $this->queue(self::MODERN);

        $result = $this->runLane($this->factory->builder(['enforceComposerCooldown' => '1'])->build());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
    }

    #[Test]
    public function enforcementPassesACorrectCooldown(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $result = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    #[Test]
    public function anOlderComposerIsAFindingAndFailsWhenEnforced(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue('Composer version 2.8.0 2026-01-01 00:00:00');

        $result = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('Composer 2.8.0 is older than 2.11', $this->factory->output->fetch());
    }

    #[Test]
    public function aVersionProbeThatFailsIsAFindingByName(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->factory->processes->willSucceed()->willFail(1, 'boom')->willSucceed()->willSucceed()->willSucceed();

        $result = $this->runLane();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('could not read the installed Composer version', $this->factory->output->fetch());
    }

    #[Test]
    public function anUnreadableComposerJsonIsNamedAndDoesNotFailAReportOnlyLane(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->queueWithoutVersionProbe();

        $result  = $this->runLane();
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::UNREADABLE . ': ', $printed);
        self::assertStringContainsString(self::REPORT_ONLY_NOTE, $printed);
        self::assertCount(4, $this->factory->processes->specs, 'diagnose, audit, normalize and dump-autoload all ran');
    }

    #[Test]
    public function aComposerJsonThatIsNotJsonIsNamedAndDoesNotFailAReportOnlyLane(): void
    {
        $this->factory->project->write(self::ROOT_MANIFEST, '{ not json');
        $this->queueWithoutVersionProbe();

        $result = $this->runLane();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::UNREADABLE . ': ', $this->factory->output->fetch());
    }

    #[Test]
    public function anUnreadableComposerJsonFailsAnEnforcedLaneButStillLetsTheAuditRun(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->queueWithoutVersionProbe();

        $result  = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString(self::UNREADABLE, $result->summary);
        self::assertStringContainsString(ComposerChecksTool::IDENTIFIER, $printed);
        self::assertCount(4, $this->factory->processes->specs, 'the audit and later steps ran after the finding');
    }

    #[Test]
    public function anAuditFailureAndAnEnforcedCooldownFindingAreBothReported(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->factory->processes->willSucceed()->willFail(1, 'advisory');

        $result = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('composer audit found advisories', $result->summary);
        self::assertStringContainsString(self::UNREADABLE, $result->summary);
    }

    #[Test]
    public function optingOutNeverReadsComposerJsonForTheCooldown(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->queueWithoutVersionProbe();
        $config = $this->factory->builder()
            ->withComposerCooldownEnforced(true)
            ->withoutComposerCooldownCheck('dependencies are resolved by a mirror that enforces its own delay')
            ->build()
        ;

        $result  = $this->runLane($config);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringNotContainsString(self::REPORT_ONLY, $printed);
        self::assertStringNotContainsString(self::NO_COOLDOWN, $printed);
        self::assertCount(4, $this->factory->processes->specs);
    }

    #[Test]
    public function optingOutPrintsTheReasonOnEveryRunAndSkipsTheCheck(): void
    {
        $this->factory->processes->willSucceed()->willSucceed()->willSucceed()->willSucceed();
        $config = $this->factory->builder()
            ->withComposerCooldownEnforced(true)
            ->withoutComposerCooldownCheck('dependencies are resolved by a mirror that enforces its own delay')
            ->build()
        ;

        $result  = $this->runLane($config);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString('Composer cooldown check skipped for this project (withoutComposerCooldownCheck): dependencies are resolved by a mirror that enforces its own delay', $printed);
        self::assertStringNotContainsString(self::NO_COOLDOWN, $printed);
        self::assertCount(4, $this->factory->processes->specs, 'no version probe runs');
    }

    #[Test]
    public function everySecurityOverrideIsListedOnEveryRunEvenWhenAllIsWell(): void
    {
        $this->writeComposerJson($this->goodPolicy(['thirdparty/lib' => self::OVERRIDE]));
        $this->queue(self::MODERN);

        $result  = $this->runLane();
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString("Security overrides in force (config.policy.cooldown.ignore):\n  - thirdparty/lib: CVE-2026-1234, fixed in 1.2.3, remove after 2026-11-20\n", $printed);
        self::assertStringContainsString(self::ROOT_IN_PLACE, $printed);
    }

    #[Test]
    public function anExpiredOverrideIsAFindingJudgedAgainstTheClock(): void
    {
        $this->writeComposerJson($this->goodPolicy(['thirdparty/lib' => self::OVERRIDE]));
        $this->queue(self::MODERN);

        $result = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build(), self::NOVEMBER_TWENTY_FIRST);

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('2026-11-20 has passed', $this->factory->output->fetch());
    }

    #[Test]
    public function anInternalVendorTheProjectNamedMustBeExemptedToo(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);
        $config = $this->factory->builder()
            ->withComposerCooldownEnforced(true)
            ->withComposerCooldownInternalVendors('acme-tools')
            ->build()
        ;

        $result = $this->runLane($config);

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertStringContainsString('"acme-tools/*"', $this->factory->output->fetch());
    }

    /** A repository can hold more than one Composer project; each gets the check the root one does (#394). */
    #[Test]
    public function aNestedManifestWithNoCooldownIsNamedAndDoesNotFailAReportOnlyLane(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::NESTED_HEADING . ' (1 checked)', $printed);
        self::assertStringContainsString(self::TOOL_MANIFEST . ': ' . self::NO_COOLDOWN, $printed);
        self::assertStringContainsString(self::REPORT_ONLY_NOTE, $printed);
    }

    #[Test]
    public function enforcementFailsOnANestedFindingAndCountsItWithTheRootOnes(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(self::ENFORCED_ONE, $result->summary);
    }

    #[Test]
    public function aRootFindingAndANestedOneAreBothCounted(): void
    {
        $this->queue(self::MODERN);
        $this->writeNested(['name' => self::NESTED_NAME]);

        $result = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(self::ENFORCED_TWO, $result->summary);
    }

    #[Test]
    public function aNestedManifestThatSwitchesTheCooldownOffIsNamed(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested(['name' => self::NESTED_NAME, 'config' => ['policy' => ['cooldown' => false]]]);
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);

        self::assertStringContainsString(self::TOOL_MANIFEST . ': config.policy.cooldown is false', $this->factory->output->fetch());
    }

    /** The root's line is about the root alone: a nested finding follows it, so the line must not read as the project's verdict. */
    #[Test]
    public function theRootLineSaysItIsAboutTheRootWhenANestedFileHasAFinding(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);
        $printed = $this->factory->output->fetch();

        self::assertStringContainsString(self::ROOT_IN_PLACE . "\n\n" . self::NESTED_HEADING . ' (1 checked) have 1 finding(s):', $printed);
        self::assertStringNotContainsString("is in place.\n", $printed);
    }

    #[Test]
    public function aNestedManifestWithACorrectCooldownIsInPlaceAndNamesNoFinding(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(), 'name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::NESTED_HEADING . ' (1 checked): the cooldown policy is in place in each.', $printed);
        self::assertStringNotContainsString(self::TOOL_MANIFEST . ': ', $printed);
    }

    #[Test]
    public function anUnreadableNestedManifestIsNamedAndCountsWhenEnforced(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->factory->project->write(self::TOOL_MANIFEST, '{');
        $this->queue(self::MODERN);

        $result = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(self::ENFORCED_ONE, $result->summary);
        self::assertStringContainsString(self::TOOL_MANIFEST . ': ' . self::UNREADABLE, $this->factory->output->fetch());
    }

    #[Test]
    public function aReportOnlyProjectThatIsNotAGitWorkTreeSaysTheNestedManifestsWereNotChecked(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles(null);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::NESTED_HEADING . ' not checked: the project is not a git work tree, so there is no file list to read them from.', $printed);
    }

    /** A repository git will not read is not reported as no repository. */
    #[Test]
    public function aReportOnlyProjectWhoseRepositoryGitWillNotReadIsToldSo(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->factory->project->write('.git/HEAD', "ref: refs/heads/main\n");
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles(null);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::NESTED_HEADING . ' not checked: git cannot read the repository at ' . $this->factory->project->path . ', so there is no file list to read them from.', $printed);
        self::assertStringNotContainsString('not a git work tree', $printed);
    }

    /** A project that asked for enforcement is not told its nested manifests are fine when they could not be listed. */
    #[Test]
    public function anEnforcingProjectWhoseFilesCannotBeListedFailsNamingTheCause(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles(null, $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(self::ENFORCED_ONE, $result->summary);
        self::assertStringContainsString(self::NESTED_UNLISTED, $printed);
        self::assertStringNotContainsString('so there is no file list to read them from', $printed);
    }

    #[Test]
    public function anEnforcingProjectWhoseRootCannotBeReadAndWhoseFilesCannotBeListedHasBothFindings(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->queueWithoutVersionProbe();

        $result  = $this->runWithFiles(null, $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(self::ENFORCED_TWO, $result->summary);
        self::assertStringContainsString(self::NESTED_UNLISTED, $printed);
    }

    #[Test]
    public function anEnforcingProjectThatOptedOutIsNeverFailedForFilesThatCannotBeListed(): void
    {
        $this->queueWithoutVersionProbe();

        $result = $this->runWithFiles(null, $this->factory->builder()->withComposerCooldownEnforced(true)->withoutComposerCooldownCheck('built from a fixed lock file only')->build());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringNotContainsString(self::NESTED_UNLISTED, $this->factory->output->fetch());
    }

    /** The version of Composer is one fact about the host, not one per manifest. */
    #[Test]
    public function theComposerVersionFindingIsNotRepeatedForANestedManifest(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(), 'name' => self::NESTED_NAME]);
        $this->queue('Composer version 2.8.0 2026-01-01 00:00:00');

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(self::ENFORCED_ONE, $result->summary);
        self::assertSame(1, substr_count($printed, 'is older than 2.11'));
    }

    #[Test]
    public function optingOutNeverAsksForTheProjectsFiles(): void
    {
        $files = new FixedProjectFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);
        $this->queueWithoutVersionProbe();

        $this->runWithProjectFiles($files, $this->factory->builder()->withoutComposerCooldownCheck('built from a fixed lock file only')->build());

        self::assertSame(0, $files->asked);
        self::assertStringNotContainsString(self::NESTED_HEADING, $this->factory->output->fetch());
    }

    #[Test]
    public function aNestedManifestIsJudgedForItsOwnVendor(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(), 'name' => 'other-vendor/tool']);
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);

        self::assertStringContainsString(self::TOOL_MANIFEST . ': config.policy.cooldown.ignore has no "other-vendor/*" entry', $this->factory->output->fetch());
    }

    #[Test]
    public function aNestedManifestsSecurityOverrideIsListedWithItsFile(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(['thirdparty/lib' => self::OVERRIDE]), 'name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);

        self::assertStringContainsString(
            "Security overrides in force in those files (config.policy.cooldown.ignore):\n  - " . self::TOOL_MANIFEST . ': thirdparty/lib: CVE-2026-1234, fixed in 1.2.3, remove after 2026-11-20' . "\n",
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function noOverrideHeadingIsPrintedForNestedManifestsThatHaveNone(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(), 'name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);

        self::assertStringNotContainsString('Security overrides in force in those files', $this->factory->output->fetch());
    }

    #[Test]
    public function anUnreadableRootManifestDoesNotHideTheNestedOnes(): void
    {
        $this->factory->project->write(self::ROOT_MANIFEST, '{not json');
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertStringContainsString(self::TOOL_MANIFEST . ': ' . self::NO_COOLDOWN, $printed);
        self::assertSame(self::ENFORCED_TWO, $result->summary);
    }

    /** A nested file's override is judged against the clock the lane was given, not a fixed date. */
    #[Test]
    public function aNestedManifestsExpiredSecurityOverrideIsAFindingJudgedAgainstTheClock(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(['thirdparty/lib' => self::OVERRIDE]), 'name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build(), self::NOVEMBER_TWENTY_FIRST);
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(self::ENFORCED_ONE, $result->summary);
        self::assertStringContainsString(self::TOOL_MANIFEST . ': ', $printed);
        self::assertStringContainsString('2026-11-20 has passed', $printed);
    }

    /** An override in force is listed, not counted: it is not a finding. */
    #[Test]
    public function aNestedManifestsValidSecurityOverrideIsListedAndDoesNotFailAnEnforcedLane(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy(['thirdparty/lib' => self::OVERRIDE]), 'name' => self::NESTED_NAME]);
        $this->queue(self::MODERN);

        $result  = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertStringContainsString(self::NESTED_HEADING . ' (1 checked): the cooldown policy is in place in each.', $printed);
        self::assertStringContainsString('  - ' . self::TOOL_MANIFEST . ': thirdparty/lib: CVE-2026-1234', $printed);
    }

    /** The heading says how many files were checked and how many findings they hold, which are different numbers. */
    #[Test]
    public function theNestedHeadingCountsTheFilesCheckedAndTheFindingsSeparately(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->factory->project->write(self::SECOND_TOOL_MANIFEST, \Safe\json_encode([...$this->goodPolicy(), 'name' => 'acme/other'], JSON_THROW_ON_ERROR));
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST, self::SECOND_TOOL_MANIFEST]);

        self::assertStringContainsString(self::NESTED_HEADING . " (2 checked) have 1 finding(s):\n\n  - " . self::TOOL_MANIFEST . ': ' . self::NO_COOLDOWN, $this->factory->output->fetch());
    }

    #[Test]
    public function theRootsOwnUnreadableLineIsPrintedBeforeTheNestedBlockAndNamesTheFile(): void
    {
        \Safe\unlink($this->factory->project->path . self::COMPOSER_JSON);
        $this->writeNested(['name' => self::NESTED_NAME]);
        $this->queueWithoutVersionProbe();

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST]);
        $printed = $this->factory->output->fetch();

        $rootLine = "\n" . self::UNREADABLE . ': there is no such file: ' . $this->factory->project->path . self::COMPOSER_JSON . "\n";
        self::assertStringContainsString($rootLine, $printed);
        self::assertLessThan(strpos($printed, self::NESTED_HEADING), strpos($printed, $rootLine), 'the root line comes before the nested block');
    }

    #[Test]
    public function aNestedManifestMustExemptTheInternalVendorsTheProjectNamed(): void
    {
        $this->writeComposerJson([...$this->goodPolicy(), 'config' => ['policy' => ['cooldown' => ['period' => '7 days', 'ignore' => ['acme/*' => 'ours', 'acme-tools/*' => 'ours']]]]]);
        $this->writeNested($this->goodPolicy());
        $this->queue(self::MODERN);
        $config = $this->factory->builder()->withComposerCooldownInternalVendors('acme-tools')->build();

        $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $config);

        self::assertStringContainsString(self::TOOL_MANIFEST . ': config.policy.cooldown.ignore has no "acme-tools/*" entry', $this->factory->output->fetch());
    }

    #[Test]
    public function aProjectWithOnlyItsRootManifestSaysNothingAboutNestedOnes(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, 'src/Foo.php']);

        self::assertStringNotContainsString(self::NESTED_HEADING, $this->factory->output->fetch());
    }

    #[Test]
    public function aNestedManifestUnderAnIgnoredPathIsNotChecked(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->factory->project->write(self::FIXTURE_MANIFEST, '{"name": "fixture/p"}');
        $this->queue(self::MODERN);

        $this->runWithFiles([self::ROOT_MANIFEST, self::FIXTURE_MANIFEST], $this->factory->builder()->withIgnoredPaths('tests/assets')->build());
        $printed = $this->factory->output->fetch();

        self::assertStringNotContainsString(self::FIXTURE_MANIFEST, $printed);
        self::assertStringNotContainsString(self::NESTED_HEADING, $printed);
    }

    /** The root's dependency reason is judged by the lock beside the root manifest. */
    #[Test]
    public function aDependencyReasonIsBorneOutByTheRootLock(): void
    {
        $this->writeComposerJson($this->goodPolicy($this->dependencyOverrides()));
        $this->factory->project->write('composer.lock', self::LINKING_LOCK);
        $this->queue(self::MODERN);

        $result = $this->runLane($this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    /** A nested file's dependency reason is judged by its own lock, not the root's. */
    #[Test]
    public function aNestedDependencyReasonIsBorneOutByTheLockBesideIt(): void
    {
        $this->writeComposerJson($this->goodPolicy());
        $this->writeNested([...$this->goodPolicy($this->dependencyOverrides()), 'name' => self::NESTED_NAME]);
        $this->factory->project->write('tools/a/composer.lock', self::LINKING_LOCK);
        $this->queue(self::MODERN);

        $result = $this->runWithFiles([self::ROOT_MANIFEST, self::TOOL_MANIFEST], $this->factory->builder()->withComposerCooldownEnforced(true)->build());

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
    }

    /** @return array<string, string> an override and a package that moves because of it */
    private function dependencyOverrides(): array
    {
        return [
            self::OVERRIDDEN    => self::OVERRIDE,
            'thirdparty/needed' => str_replace('SECURITY ', 'SECURITY dependency of ' . self::OVERRIDDEN . ' ', self::OVERRIDE),
        ];
    }

    /**
     * @param array<string, mixed> $json
     */
    private function writeNested(array $json): void
    {
        $this->factory->project->write(self::TOOL_MANIFEST, \Safe\json_encode($json, JSON_THROW_ON_ERROR));
    }

    /** @param list<string>|null $files */
    private function runWithFiles(?array $files, ?QaConfigDto $config = null, int $now = self::NOVEMBER_SECOND): ToolResultDto
    {
        return $this->runWithProjectFiles(new FixedProjectFiles($files), $config, $now);
    }

    private function runWithProjectFiles(FixedProjectFiles $files, ?QaConfigDto $config = null, int $now = self::NOVEMBER_SECOND): ToolResultDto
    {
        $tool = new ComposerChecksTool(self::COMPOSER, new RedundantSuggestDetector(), new CooldownPolicyChecker(), new MutableClock($now), $files, globalConfig: new ComposerGlobalConfig([]));

        return $tool->run($this->factory->context($config ?? $this->factory->builder()->build()));
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, mixed>
     */
    private function goodPolicy(array $overrides = []): array
    {
        return [
            'name'   => 'acme/app',
            'type'   => 'project',
            'config' => ['policy' => ['cooldown' => [
                'period' => '7 days',
                'ignore' => ['acme/*' => self::REASON, ...$overrides],
            ]]],
        ];
    }

    /**
     * @param array<string, mixed> $json
     */
    private function writeComposerJson(array $json): void
    {
        $this->factory->project->write(self::ROOT_MANIFEST, \Safe\json_encode($json, JSON_THROW_ON_ERROR));
    }

    private function queue(string $versionOutput): void
    {
        $this->factory->processes->willSucceed()->willSucceed($versionOutput)->willSucceed()->willSucceed()->willSucceed();
    }

    private function queueWithoutVersionProbe(): void
    {
        $this->factory->processes->willSucceed()->willSucceed()->willSucceed()->willSucceed();
    }

    private function runLane(?QaConfigDto $config = null, int $now = self::NOVEMBER_SECOND): ToolResultDto
    {
        $tool = new ComposerChecksTool(self::COMPOSER, new RedundantSuggestDetector(), new CooldownPolicyChecker(), new MutableClock($now), new FixedProjectFiles([self::ROOT_MANIFEST]), globalConfig: new ComposerGlobalConfig([]));

        return $tool->run($this->factory->context($config ?? $this->factory->builder()->build()));
    }
}
