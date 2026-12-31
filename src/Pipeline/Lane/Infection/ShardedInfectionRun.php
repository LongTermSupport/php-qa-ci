<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\Infection;

use Closure;
use JsonException;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\ShardReportDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;

/**
 * One shard of a split Infection run. A dry run lists every mutant of the run;
 * the shard takes every n-th of the sorted ids, runs those with `--id` and no
 * floor, and writes the counts ShardCombiner scores. A report is written only
 * for a shard that judged exactly the mutants it was given.
 *
 * @internal
 */
final readonly class ShardedInfectionRun
{
    /** Where the shard reports are written, under var/qa/. */
    public const string REPORT_DIR = 'infection-shard';

    /** The prefix of the score floor arguments, which no single shard is held to. */
    private const string FLOOR_ARGUMENT = '--min-';

    /** No floor: given outright, so that none set in infection.json applies either. */
    private const array NO_FLOOR = ['--min-msi=0', '--min-covered-msi=0'];

    /** The infection lane's identifier. */
    private const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.infection';

    public function __construct(
        private MutantListing $listing = new MutantListing(),
        private VacuousKillDetector $vacuousKills = new VacuousKillDetector(),
    ) {
    }

    /**
     * @param Closure(list<string>): ProcessResultDto $infect  runs infection.phar with these arguments
     * @param string                                  ...$args the arguments of the unsplit run
     */
    public function run(
        ToolContext $context,
        InfectionShardDto $shard,
        Closure $infect,
        string $configPath,
        string $jsonLog,
        int $minMsi,
        int $minCoveredMsi,
        bool $passesWithNoMutant,
        string ...$args,
    ): ToolResultDto {
        $config = \Safe\json_decode(\Safe\file_get_contents($configPath), true);
        if (\is_array($config) && isset($config['maxTimeouts'])) {
            return $this->failed($context, 'infection.json sets maxTimeouts, which no single shard can judge');
        }

        $args   = [...self::NO_FLOOR, ...array_values(array_filter($args, static fn (string $arg): bool => !str_starts_with($arg, self::FLOOR_ARGUMENT)))];
        $listed = $infect(['--dry-run', ...$args]);
        if (!$listed->succeeded()) {
            return $this->failed($context, \sprintf('listing the mutants failed (%s)', $listed->describeExit()));
        }

        try {
            $ids = $this->listing->ids($this->takeLog($jsonLog));
        } catch (JsonException $jsonException) {
            return $this->crashed($context, $jsonException->getMessage());
        }

        $own      = [];
        $assigned = 0;
        $group    = -1;
        $previous = null;
        foreach ($ids as $id) {
            $group += $id === $previous ? 0 : 1;
            $previous = $id;
            if ($group % $shard->count === $shard->index - 1) {
                $own['--id=' . $id] = true;
                ++$assigned;
            }
        }

        $context->writeln(\sprintf('Infection: shard %s judges %d of the %d mutant(s) listed.', $shard->label(), $assigned, \count($ids)));
        $report = static fn (int $detected, int $tested, int $covered, int $judged, int $vacuous): ShardReportDto => new ShardReportDto(
            $shard->index,
            $shard->count,
            hash('sha256', implode("\n", $ids)),
            \count($ids),
            $assigned,
            $detected,
            $tested,
            $covered,
            $judged,
            $vacuous,
            $minMsi,
            $minCoveredMsi,
            $passesWithNoMutant,
        );
        // With no `--id` Infection would run every mutant.
        if ([] === $own) {
            return $this->write($context, $shard, $report(0, 0, 0, 0, 0));
        }

        $result = $infect([...array_keys($own), ...$args]);
        if (!$result->succeeded()) {
            return $this->failed($context, \sprintf('Infection failed (%s)', $result->describeExit()));
        }

        try {
            $log       = $this->takeLog($jsonLog);
            $judged    = \count($this->listing->ids($log));
            $judgement = $this->vacuousKills->scored($log);
        } catch (JsonException $jsonException) {
            return $this->crashed($context, $jsonException->getMessage());
        }

        if ($judged !== $assigned) {
            return $this->crashed($context, \sprintf('the shard was given %d mutant(s) and judged %d', $assigned, $judged));
        }

        return $this->write($context, $shard, $report((int)$judgement->detected, (int)$judgement->tested, (int)$judgement->testedCovered, $judgement->judged, \count($judgement->vacuous)));
    }

    /** Removes this shard's earlier report, so a shard that fails now leaves none behind. */
    public function discardReport(ToolContext $context, InfectionShardDto $shard): void
    {
        $report = $this->reportPath($context, $shard);
        if (is_file($report)) {
            \Safe\unlink($report);
        }
    }

    /** A diff run with nothing to mutate: the combine step still needs every shard's report. */
    public function nothingToMutate(ToolContext $context, InfectionShardDto $shard, int $minMsi, int $minCoveredMsi): void
    {
        $this->write($context, $shard, new ShardReportDto($shard->index, $shard->count, 'nothing', 0, 0, 0, 0, 0, 0, 0, $minMsi, $minCoveredMsi, true));
    }

    /** The log of the run just made, removed so the next run's cannot be mistaken for it. */
    private function takeLog(string $jsonLog): string
    {
        if (!is_file($jsonLog)) {
            throw new JsonException(\sprintf('Infection wrote no JSON log at %s', $jsonLog));
        }

        $log = \Safe\file_get_contents($jsonLog);
        \Safe\unlink($jsonLog);

        return $log;
    }

    private function write(ToolContext $context, InfectionShardDto $shard, ShardReportDto $report): ToolResultDto
    {
        $context->logDir(self::REPORT_DIR);
        \Safe\file_put_contents($this->reportPath($context, $shard), $report->toJson());

        return ToolResultDto::passed();
    }

    private function reportPath(ToolContext $context, InfectionShardDto $shard): string
    {
        return $context->config->paths->varDir . '/' . self::REPORT_DIR . '/' . $shard->reportName();
    }

    private function failed(ToolContext $context, string $why): ToolResultDto
    {
        $context->writeln('Infection: ' . $why . '.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('Infection shard: ' . $why);
    }

    private function crashed(ToolContext $context, string $why): ToolResultDto
    {
        $context->writeln('Infection: ' . $why . '.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('Infection shard: ' . $why);
    }
}
