<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\Infection;

use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto;
use LTS\PHPQA\Pipeline\Lane\Infection\ShardCombiner;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * A split run must never pass on less than the whole run: every shard present,
 * each having judged what it was given, and the shares adding up.
 *
 * @internal
 */
#[CoversClass(ShardCombiner::class)]
#[UsesClass(InfectionShardDto::class)]
#[UsesClass(ShardReportDto::class)]
#[Small]
final class ShardCombinerTest extends TestCase
{
    private const string DIGEST = 'digest';

    private const string NO_DIGEST = 'none';

    private const string DIR = 'reports';

    private TempDir $reports;

    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->reports = TempDir::create('phpqa-shards');
        $this->output  = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        $this->reports->remove();
    }

    #[Test]
    public function theSharesAreScoredAsOneRun(): void
    {
        // 90% and 76% alone: together 83% of 100 against a floor of 82.
        $this->write($this->report(1, detected: 45), $this->report(2, detected: 38));

        self::assertSame(0, $this->combine(2));
        self::assertStringContainsString('MSI 83% (floor 82%), covered MSI 83% (floor 82%) over 100 mutant(s) in 2 shard(s)', $this->output->fetch());
    }

    #[Test]
    public function aScoreBelowTheFloorFails(): void
    {
        $this->write($this->report(1, detected: 41), $this->report(2, detected: 40));

        self::assertSame(1, $this->combine(2));
        self::assertStringContainsString('below its floor', $this->output->fetch());
    }

    #[Test]
    public function killsNoTestMadeDoNotCountTowardsTheFloor(): void
    {
        $this->write($this->report(1, detected: 42), $this->report(2, detected: 42, vacuous: 3));

        self::assertSame(1, $this->combine(2));
        self::assertStringContainsString('3 kill(s) no test made', $this->output->fetch());
    }

    /** As the unsplit run: a suite that never starts is a failure whatever the floors. */
    #[Test]
    public function aRunWhoseEveryKillRanNoTestFailsWhateverTheFloors(): void
    {
        $this->write(new ShardReportDto(1, 1, self::DIGEST, 2, 2, 2, 2, 2, 2, 2, 0, 0, false));

        self::assertSame(1, $this->combine(1));
        self::assertStringContainsString('does not start', $this->output->fetch());
    }

    #[Test]
    public function aRunWithNoMutantAndNoFloorPasses(): void
    {
        $this->write(new ShardReportDto(1, 1, self::NO_DIGEST, 0, 0, 0, 0, 0, 0, 0, 0, 0, false));

        self::assertSame(0, $this->combine(1));
    }

    #[Test]
    public function theCommandScoresTheNamedDirectory(): void
    {
        $this->write($this->report(1, detected: 45), $this->report(2, detected: 45));

        self::assertSame(0, new ShardCombiner()->fromArguments($this->output, $this->reports->path, '2'));
    }

    #[Test]
    #[DataProvider('badArguments')]
    public function theCommandRefusesArgumentsItCannotRead(string ...$arguments): void
    {
        self::assertSame(2, new ShardCombiner()->fromArguments($this->output, ...$arguments));
        self::assertStringContainsString('usage: infection-combine', $this->output->fetch());
    }

    /** @return iterable<string, list<string>> */
    public static function badArguments(): iterable
    {
        yield 'none' => [];
        yield 'no count' => [self::DIR];
        yield 'zero shards' => [self::DIR, '0'];
        yield 'not a count' => [self::DIR, 'four'];
        yield 'too many' => [self::DIR, '2', '3'];
    }

    #[Test]
    public function aMissingShardFails(): void
    {
        $this->write($this->report(1, detected: 50));

        self::assertSame(1, $this->combine(2));
        self::assertStringContainsString('no report from shard 2/2', $this->output->fetch());
    }

    #[Test]
    #[DataProvider('disagreements')]
    public function shardsThatDoNotDescribeOneWholeRunFail(string $second, string $said): void
    {
        $this->write($this->report(1, detected: 50));
        $this->reports->write('shard-2-of-2.json', $second);

        self::assertSame(1, $this->combine(2));
        self::assertStringContainsString($said, $this->output->fetch());
    }

    /** @return iterable<string, array{string, string}> */
    public static function disagreements(): iterable
    {
        yield 'another list' => [new ShardReportDto(2, 2, 'other', 100, 50, 50, 50, 50, 50, 0, 82, 82, false)->toJson(), 'did not list the same mutants'];
        yield 'a share short' => [new ShardReportDto(2, 2, self::DIGEST, 100, 49, 49, 49, 49, 49, 0, 82, 82, false)->toJson(), 'given 99 of the 100 mutant(s)'];
        yield 'another floor' => [new ShardReportDto(2, 2, self::DIGEST, 100, 50, 50, 50, 50, 50, 0, 0, 0, false)->toJson(), 'did not list the same mutants'];
        yield 'another shard' => [new ShardReportDto(1, 2, self::DIGEST, 100, 50, 50, 50, 50, 50, 0, 82, 82, false)->toJson(), 'says it is shard 1/2'];
        yield 'not a report' => ['{', 'could not be read'];
    }

    #[Test]
    #[DataProvider('emptyRuns')]
    public function aRunWithNoMutantPassesOnlyWhereTheUnsplitRunWould(bool $passes, int $exit): void
    {
        $this->write(new ShardReportDto(1, 1, self::NO_DIGEST, 0, 0, 0, 0, 0, 0, 0, 82, 82, $passes));

        self::assertSame($exit, $this->combine(1));
    }

    /** @return iterable<string, array{bool, int}> */
    public static function emptyRuns(): iterable
    {
        yield 'a diff run' => [true, 0];
        yield 'a full run' => [false, 1];
    }

    private function report(int $index, int $detected, int $vacuous = 0): ShardReportDto
    {
        return new ShardReportDto($index, 2, self::DIGEST, 100, 50, $detected, 50, 50, $detected, $vacuous, 82, 82, false);
    }

    private function write(ShardReportDto ...$reports): void
    {
        foreach ($reports as $report) {
            $this->reports->write(new InfectionShardDto($report->index, $report->count)->reportName(), $report->toJson());
        }
    }

    private function combine(int $shards): int
    {
        return new ShardCombiner()->combine($this->output, $this->reports->path, $shards);
    }
}
