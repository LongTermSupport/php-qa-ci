<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Infection;

use JsonException;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto;
use RoundingMode;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scores a split Infection run as one. It passes only when every shard left a
 * report, all of them listed the same mutants under the same floors, and their
 * shares add up to that list; the summed counts are then held to the floors
 * with Infection's own formula, and again without the kills no test made.
 *
 * @internal
 */
final readonly class ShardCombiner
{
    /** The start of every line this prints. */
    private const string PREFIX = 'Infection shards: ';

    /** A number of shards: a whole number from 1. */
    private const string SHARD_COUNT = '#\A[1-9]\d*\z#';

    /**
     * The command line: `infection-combine <report directory> <number of shards>`.
     *
     * @return int the exit code: as combine(), or 2 for arguments it cannot read
     */
    public function fromArguments(OutputInterface $output, string ...$arguments): int
    {
        [$reportDir, $shards, $excess] = [...array_values($arguments), null, null, null];
        if (null === $reportDir || null === $shards || null !== $excess || 1 !== \Safe\preg_match(self::SHARD_COUNT, $shards)) {
            $output->writeln('usage: infection-combine <report directory> <number of shards>');

            return 2;
        }

        return $this->combine($output, $reportDir, (int)$shards);
    }

    /** @return int the exit code: 0 when the whole run passes, else 1 */
    public function combine(OutputInterface $output, string $reportDir, int $shards): int
    {
        $reports = [];
        for ($index = 1; $index <= $shards; ++$index) {
            $shard = new InfectionShardDto($index, $shards);
            $file  = $reportDir . '/' . $shard->reportName();
            if (!is_file($file)) {
                return $this->fail($output, \sprintf('no report from shard %s (%s), so its mutants were not judged', $shard->label(), $file));
            }

            try {
                $report = ShardReportDto::fromJson(\Safe\file_get_contents($file));
            } catch (JsonException $jsonException) {
                return $this->fail($output, \sprintf('%s could not be read: %s', $file, $jsonException->getMessage()));
            }

            if ($report->index !== $index || $report->count !== $shards) {
                return $this->fail($output, \sprintf('%s says it is shard %d/%d', $file, $report->index, $report->count));
            }

            $reports[] = $report;
        }

        return $this->score($output, ...$reports);
    }

    private function score(OutputInterface $output, ShardReportDto ...$reports): int
    {
        $first = array_first($reports);
        if (null === $first) {
            return $this->fail($output, 'there is no shard to score');
        }

        $runs = array_unique(array_map(static fn (ShardReportDto $report): string => implode('|', [$report->listDigest, $report->listed, $report->minMsi, $report->minCoveredMsi, (int)$report->passesWithNoMutant]), $reports));
        if (1 !== \count($runs)) {
            return $this->fail($output, 'the shards did not list the same mutants under the same floors, so their shares are not one run');
        }

        $sum      = static fn (string $count): int => array_sum(array_column(array_map(get_object_vars(...), $reports), $count));
        $assigned = $sum('assigned');
        if ($assigned !== $first->listed) {
            return $this->fail($output, \sprintf('the shards were given %d of the %d mutant(s) listed', $assigned, $first->listed));
        }

        $judged  = $sum('judged');
        $vacuous = $sum('vacuous');
        if ($judged > 0 && $vacuous === $judged) {
            return $this->fail($output, 'no test ran for any mutant counted as killed, so the test suite does not start under Infection');
        }

        $tested = $sum('tested');
        if (0 === $tested) {
            return $first->passesWithNoMutant || (0 === $first->minMsi && 0 === $first->minCoveredMsi)
                ? $this->pass($output, 'no mutant to judge')
                : $this->fail($output, 'no mutant was judged, so the floors are not met');
        }

        $detected = $sum('detected');
        $covered  = $sum('testedCovered');
        $msi      = $this->share($detected, $tested);
        $inCover  = $this->share($detected, $covered);
        $scores   = \sprintf('MSI %s%% (floor %d%%), covered MSI %s%% (floor %d%%) over %d mutant(s) in %d shard(s)', $msi, $first->minMsi, $inCover, $first->minCoveredMsi, $tested, \count($reports));

        if ($msi < $first->minMsi || $inCover < $first->minCoveredMsi) {
            return $this->fail($output, $scores . ': a score is below its floor');
        }

        if ($this->share($detected - $vacuous, $tested) < $first->minMsi || $this->share($detected - $vacuous, $covered) < $first->minCoveredMsi) {
            return $this->fail($output, \sprintf('%s, but only by counting %d kill(s) no test made', $scores, $vacuous));
        }

        return $this->pass($output, $scores);
    }

    /** As Infection rounds a score: to two places, half up; over no mutants, 0. */
    private function share(int $detected, int $of): float
    {
        return 0 === $of ? 0.0 : round(100 * $detected / $of, 2, RoundingMode::HalfAwayFromZero);
    }

    private function pass(OutputInterface $output, string $message): int
    {
        $output->writeln(self::PREFIX . $message . '.');

        return 0;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln(self::PREFIX . $message . '.');
        $output->writeln('🪪  phpqaci.infection  (vendor/bin/rule-doc phpqaci.infection)');

        return 1;
    }
}
