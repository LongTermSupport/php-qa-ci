<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Infection;

use Closure;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\KillJudgementDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\VacuousKillDto;
use LTS\PHPQA\Pipeline\Lane\Infection\MutantListing;
use LTS\PHPQA\Pipeline\Lane\Infection\ShardedInfectionRun;
use LTS\PHPQA\Pipeline\Lane\Infection\VacuousKillDetector;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ShardedInfectionRun::class)]
#[UsesClass(InfectionShardDto::class)]
#[UsesClass(ShardReportDto::class)]
#[UsesClass(KillJudgementDto::class)]
#[UsesClass(VacuousKillDto::class)]
#[UsesClass(MutantListing::class)]
#[UsesClass(VacuousKillDetector::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[Small]
final class ShardedInfectionRunTest extends TestCase
{
    private const array ARGS = ['--threads=2', '--min-msi=82', '--min-covered-msi=82', 'src/A.php'];

    private const string PASSING = "PHPUnit 13.4.1 by Sebastian Bergmann.\n\nRuntime:       PHP 8.5\n\nFAILURES!";

    private ContextFactory $factory;

    private string $jsonLog;

    private string $config;

    /** @var list<list<string>> */
    private array $runs = [];

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
        $this->jsonLog = $this->factory->project->path . '/log.json';
        $this->config  = $this->factory->project->path . '/infection.json';
        $this->factory->project->write('infection.json', '{}');
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function aShardListsEveryMutantThenRunsItsOwnWithNoFloor(): void
    {
        $result = $this->shard('2/2', $this->infection(['a', 'b', 'c'], ['b']));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame([
            ['--dry-run', '--min-msi=0', '--min-covered-msi=0', '--threads=2', 'src/A.php'],
            ['--id=b', '--min-msi=0', '--min-covered-msi=0', '--threads=2', 'src/A.php'],
        ], $this->runs);
        $report = $this->report('shard-2-of-2.json');
        self::assertSame([3, 1, 1, 1, 82], [$report->listed, $report->assigned, $report->detected, $report->tested, $report->minMsi]);
    }

    /** No `--id` at all would make Infection run every mutant. */
    #[Test]
    public function aShardWithNoMutantOfItsOwnRunsNone(): void
    {
        $result = $this->shard('2/2', $this->infection(['a']));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertCount(1, $this->runs);
        self::assertSame(0, $this->report('shard-2-of-2.json')->assigned);
    }

    #[Test]
    public function aRunThatJudgesFewerThanItWasGivenFailsAndLeavesNoReport(): void
    {
        $result = $this->shard('1/1', $this->infection(['a', 'b'], ['a']));

        self::assertSame(ToolOutcomeEnum::Crashed, $result->outcome);
        self::assertFileDoesNotExist($this->reportPath('shard-1-of-1.json'));
    }

    #[Test]
    public function aFailingInfectionLeavesNoReport(): void
    {
        $result = $this->shard('1/1', static fn (array $args): ProcessResultDto => new ProcessResultDto(1, '', ''));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertFileDoesNotExist($this->reportPath('shard-1-of-1.json'));
    }

    #[Test]
    public function aConfigLimitingTimeoutsCannotBeSplit(): void
    {
        $this->factory->project->write('infection.json', '{"maxTimeouts": 1}');

        $result = $this->shard('1/2', $this->infection(['a']));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame([], $this->runs);
    }

    #[Test]
    public function aRunWithNothingToMutateStillReports(): void
    {
        $this->subject()->nothingToMutate($this->factory->context(), InfectionShardDto::fromString('1/2'), 82, 82);

        $report = $this->report('shard-1-of-2.json');
        self::assertSame(0, $report->listed);
        self::assertTrue($report->passesWithNoMutant);
    }

    private function subject(): ShardedInfectionRun
    {
        return new ShardedInfectionRun();
    }

    /** @param Closure(list<string>): ProcessResultDto $infection */
    private function shard(string $shard, Closure $infection): ToolResultDto
    {
        return $this->subject()->run($this->factory->context(), InfectionShardDto::fromString($shard), $infection, $this->config, $this->jsonLog, 82, 82, true, ...self::ARGS);
    }

    /**
     * Infection's stand-in: a dry run lists $listed, a run with ids kills $judged.
     *
     * @param list<string> $listed
     * @param list<string> $judged
     *
     * @return Closure(list<string>): ProcessResultDto
     */
    private function infection(array $listed, array $judged = []): Closure
    {
        return function (array $args) use ($listed, $judged): ProcessResultDto {
            $this->runs[] = array_values(array_filter($args, \is_string(...)));
            $ids          = \in_array('--dry-run', $args, true) ? $listed : $judged;
            \Safe\file_put_contents($this->jsonLog, \Safe\json_encode([
                'stats'  => [
                    'totalMutantsCount' => \count($ids), 'killedCount' => \count($ids), 'killedByStaticAnalysisCount' => 0,
                    'notCoveredCount'   => 0, 'errorCount' => 0, 'syntaxErrorCount' => 0, 'skippedCount' => 0,
                    'ignoredCount'      => 0, 'timeOutCount' => 0, 'msi' => [] === $ids ? 0 : 100,
                ],
                'killed' => array_map(static fn (string $id): array => ['id' => $id, 'processOutput' => self::PASSING], $ids),
            ]));

            return new ProcessResultDto(0, '', '');
        };
    }

    private function reportPath(string $name): string
    {
        return $this->factory->project->path . '/var/qa/infection-shard/' . $name;
    }

    private function report(string $name): ShardReportDto
    {
        return ShardReportDto::fromJson(\Safe\file_get_contents($this->reportPath($name)));
    }
}
