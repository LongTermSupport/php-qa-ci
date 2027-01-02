<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use Closure;
use InvalidArgumentException;
use JsonException;
use LTS\PHPQA\Filesystem\DirectoryTree;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Lane\Infection\AutoloadIncludedFilesProbe;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionDiffFilterDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\InfectionShardDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\KillJudgementDto;
use LTS\PHPQA\Pipeline\Lane\Infection\Dto\VacuousKillDto;
use LTS\PHPQA\Pipeline\Lane\Infection\IgnoredPathsInfectionConfig;
use LTS\PHPQA\Pipeline\Lane\Infection\IncludedFilesProbeInterface;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionArguments;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionDiffBaseResolver;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionDiffFilter;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionFullRunTriggers;
use LTS\PHPQA\Pipeline\Lane\Infection\InfectionSourceScope;
use LTS\PHPQA\Pipeline\Lane\Infection\PreloadedSourceFinder;
use LTS\PHPQA\Pipeline\Lane\Infection\ShardedInfectionRun;
use LTS\PHPQA\Pipeline\Lane\Infection\VacuousKillDetector;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use Safe\Exceptions\FilesystemException;

/**
 * Mutation testing: does the test suite kill injected faults? Self-contained
 * and safe for a kernel-booting suite:
 *
 *   1. Coverage is REUSED when the phpunit lane produced it this run (a full
 *      pipeline run with a non-empty coverage-xml dir) and GENERATED otherwise
 *      (`-t infection`, or a clean checkout) with one coverage run, by pcov
 *      or Xdebug (CoverageDriverEnum). That
 *      run also proves the suite green, which is what lets Infection skip its
 *      own initial run.
 *   2. Infection always gets --skip-initial-tests, so the suite is never
 *      executed a redundant second time. That skipped run is Infection's
 *      only check that the suite starts under its wrapper, so the lane makes
 *      its own: it reads every killed mutant's test output from Infection's
 *      JSON log and crashes when no test ran for any of them.
 *
 * Without a coverage driver there is no coverage: the lane skips, or fails where
 * the project set a mutation floor it then cannot enforce. What is mutated
 * is decided first (InfectionDiffBaseResolver) and printed in one line: by
 * default a branch is scoped to the files committed since its merge base
 * with the default branch, and the default branch, or a clone with no merge
 * base, runs in full. In diff mode the lane scopes mutation to the PHP files
 * changed since the base plus the sources the changed tests are named after,
 * less any infection.json's `source` leaves out (named, with why),
 * uncovered code included, and holds both MSI figures to the diff floor; an
 * empty diff skips before any coverage is generated. A change to a file
 * Infection or PHPUnit reads to decide what is mutated and whether a mutant
 * is killed (InfectionFullRunTriggers) runs in full; composer.json,
 * composer.lock and the rest of qaConfig/ do not. A file whose change is only
 * comments, docblocks or whitespace is named and not mutated. Uncommitted
 * work refuses an explicit base; in auto mode it is mutated as it is on disk
 * and named in a warning. Before coverage is generated, the lane crashes
 * when a file it would mutate is already loaded by the time PHPUnit's
 * bootstrap starts (checkPreloadedSource()), since Infection cannot swap such
 * a file for a mutant. The phar runs at low CPU priority.
 *
 * @internal
 */
final readonly class InfectionTool implements ToolInterface
{
    /** The stable identifier a failing run prints, resolved by `bin/rule-doc`. */
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.infection';

    /** The infection.json Infection runs with, a copy of the resolved one under var/qa/. */
    public const string DERIVED_CONFIG = 'infection-config/infection.json';

    /** The JSON log the lane reads each mutant's test output from, under var/qa/, unless the project's config names one. */
    public const string JSON_LOG = 'infection/infection-log.json';

    /** How many unmapped test files, or vacuously killed mutants, the lane names before summarising the rest. */
    private const int UNMAPPED_SHOWN = 10;

    /** The line pointing at the JSON log, which holds every judged mutant's test output. */
    private const string EVERY_MUTANT = '           Every mutant, with its test output: ';

    /** The indent of every line after the first of a message. */
    private const string INDENT = '           ';

    public function __construct(
        private InfectionArguments $arguments = new InfectionArguments(),
        private InfectionDiffFilter $diffFilter = new InfectionDiffFilter(),
        private IgnoredPathsInfectionConfig $ignoredPathsConfig = new IgnoredPathsInfectionConfig(),
        private InfectionDiffBaseResolver $diffBaseResolver = new InfectionDiffBaseResolver(),
        private ?EnvironmentReader $environment = null,
        private InfectionFullRunTriggers $fullRunTriggers = new InfectionFullRunTriggers(),
        private VacuousKillDetector $vacuousKills = new VacuousKillDetector(),
        private IncludedFilesProbeInterface $includedFiles = new AutoloadIncludedFilesProbe(),
        private PreloadedSourceFinder $preloadedSource = new PreloadedSourceFinder(),
        private InfectionSourceScope $sourceScope = new InfectionSourceScope(),
        private ?ShardedInfectionRun $sharded = null,
    ) {
    }

    public function name(): string
    {
        return 'infection';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $config  = $context->config;
        $paths   = $config->paths;
        $options = $config->infection;

        $environment = $this->environment ?? new EnvironmentReader(EnvironmentReader::fromProcess());

        try {
            $setting = $environment->string('infectionShard');
            $shard   = null === $setting ? null : InfectionShardDto::fromString($setting);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $context->writeln('Infection: ' . $invalidArgumentException->getMessage() . '.');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('infectionShard is not a shard');
        }

        if ($shard instanceof InfectionShardDto) {
            ($this->sharded ?? new ShardedInfectionRun())->discardReport($context, $shard);
        }

        if ($options->floorsUnenforceable) {
            $context->writeln('Infection: no coverage driver (pcov or Xdebug) is loaded, so the mutation floors this project set cannot be enforced. Load a driver, or turn the check off with phpUnitCoverage=0 or useInfection=0.');

            return ToolResultDto::failed('Infection: mutation floors set and no coverage driver (pcov or Xdebug)');
        }

        if (!$config->coverageDriver->generatesCoverage()) {
            $context->writeln('Infection: no coverage driver (pcov or Xdebug) is loaded — cannot generate coverage, so mutation testing cannot run. SKIPPING.');

            return ToolResultDto::skipped('no coverage driver (pcov or Xdebug)');
        }

        $runConfig = $this->runConfig($context);
        if ($runConfig instanceof ToolResultDto) {
            return $this->reportNothingToMutate($context, $shard, $runConfig);
        }

        [$configPath, $jsonLog, $source] = $runConfig;

        $base = $this->diffBaseResolver->resolve($options, $context->processes, $paths->projectRoot, $environment);
        $context->writeln($base->description);

        $positionalPaths = [];
        if (null !== $base->ref) {
            $scope = $this->resolveDiffScope($context, $base->ref, $base->strict, $source);
            if ($scope instanceof ToolResultDto) {
                return $this->reportNothingToMutate($context, $shard, $scope);
            }

            $positionalPaths = $scope;
        }

        $preloaded = $this->checkPreloadedSource($context, $source, ...$positionalPaths);
        if ($preloaded instanceof ToolResultDto) {
            return $preloaded;
        }

        $logsDir        = $paths->varDir . '/phpunit_logs';
        $coverageXmlDir = $logsDir . '/coverage-xml';
        $coverage       = $this->ensureCoverage($context, $coverageXmlDir, $logsDir);
        if ($coverage instanceof ToolResultDto) {
            return $coverage;
        }

        $args = [] === $positionalPaths
            ? $this->arguments->full($options, $logsDir, $configPath)
            : $this->arguments->diff($options, $logsDir, $configPath, ...$positionalPaths);

        DirectoryTree::empty($paths->varDir . '/infection');
        if (is_file($jsonLog)) {
            \Safe\unlink($jsonLog);
        }

        $infect = static fn (array $arguments): ProcessResultDto => $context->processes->run($context->php->specWithoutXdebug(
            $paths->pharDir . '/infection.phar',
            array_values(array_filter($arguments, \is_string(...))),
            $paths->projectRoot,
            [],
            true,
            lowPriority: true,
            timeout: ProcessSpecDto::TEST_SUITE_TIMEOUT_SECONDS,
        ));
        [$minMsi, $minCoveredMsi] = [] === $positionalPaths
            ? [$options->minMsi, $options->minCoveredMsi]
            : [$options->diffCoveredMsi, $options->diffCoveredMsi];
        if ($shard instanceof InfectionShardDto) {
            return ($this->sharded ?? new ShardedInfectionRun())->run($context, $shard, $infect, $configPath, $jsonLog, $minMsi, $minCoveredMsi, [] !== $positionalPaths, ...$args);
        }

        $result = $infect($args);
        $kills  = $this->judgeKills($context, $jsonLog, $result, $minMsi, $minCoveredMsi);
        if ($kills instanceof ToolResultDto) {
            return $kills;
        }

        if ($result->succeeded()) {
            return ToolResultDto::passed();
        }

        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed(\sprintf('Infection failed (%s)', $result->describeExit()));
    }

    /** A shard of a run with nothing to mutate still writes its report, which the combine step requires. */
    private function reportNothingToMutate(ToolContext $context, ?InfectionShardDto $shard, ToolResultDto $result): ToolResultDto
    {
        if ($shard instanceof InfectionShardDto && ToolOutcomeEnum::Skipped === $result->outcome) {
            $floor = $context->config->infection->diffCoveredMsi;
            ($this->sharded ?? new ShardedInfectionRun())->nothingToMutate($context, $shard, $floor, $floor);
        }

        return $result;
    }

    /**
     * The config Infection runs with and the JSON log it writes: always a copy
     * of the resolved infection.json under var/qa/, with every path made
     * absolute, the withIgnoredPaths() entries under its source directories
     * excluded, and a `logs.json` (the project's own, else JSON_LOG) for
     * judgeKills() to read. Returns the lane's result instead when the config
     * cannot be read or every source directory is ignored.
     *
     * @return array{string, string, array<array-key, mixed>}|ToolResultDto the config path, the JSON log path and the config's `source`
     */
    private function runConfig(ToolContext $context): array|ToolResultDto
    {
        $resolved = $context->configPath('infection.json');

        try {
            $derived = $this->ignoredPathsConfig->derive($resolved, IgnoredPaths::of($context->config));
            $config  = $derived ?? $this->ignoredPathsConfig->relocated($resolved);
        } catch (JsonException $jsonException) {
            $context->writeln(\sprintf('Infection: %s could not be read as JSON (%s), so the lane cannot derive the config Infection runs with.', $resolved, $jsonException->getMessage()));
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('infection.json could not be read');
        } catch (FilesystemException $filesystemException) {
            $context->writeln(\sprintf('Infection: %s could not be opened (%s), so the lane cannot derive the config Infection runs with.', $resolved, $filesystemException->getMessage()));
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('infection.json could not be read');
        }

        $source = $config['source'] ?? null;
        if (!\is_array($source) || [] === ($source['directories'] ?? [])) {
            $context->writeln(\sprintf('Infection: every source directory in %s is an ignored path (withIgnoredPaths in qaConfig/qa.php), so there is nothing to mutate. SKIPPING.', $resolved));

            return ToolResultDto::skipped('every source directory is ignored');
        }

        // An empty `logs` object reaches here as a stdClass, which holds nothing to keep.
        $logs    = \is_array($config['logs'] ?? null) ? $config['logs'] : [];
        $jsonLog = $context->config->paths->varDir . '/' . self::JSON_LOG;
        if (\is_string($logs['json'] ?? null) && str_starts_with($logs['json'], IgnoredPathsInfectionConfig::PHP_STREAM)) {
            // logs.json takes one target, and a stream cannot be read back.
            $context->writeln(\sprintf('Infection: logs.json in %s is %s, which the lane cannot read back, so this run writes the JSON log to %s instead.', $resolved, $logs['json'], $jsonLog));
        } elseif (\is_string($logs['json'] ?? null)) {
            $jsonLog = $logs['json'];
        }

        $logs['json']   = $jsonLog;
        $config['logs'] = $logs;

        $context->logDir(\dirname(self::DERIVED_CONFIG));
        $path = $context->config->paths->varDir . '/' . self::DERIVED_CONFIG;
        \Safe\file_put_contents($path, \Safe\json_encode($config, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");
        if (null !== $derived) {
            $context->writeln('Infection: the ignored paths under its source directories are excluded through ' . $path);
        }

        return [$path, $jsonLog, $source];
    }

    /**
     * Infection swaps a file for its mutant by intercepting the include that
     * loads it, from its own bootstrap on; PHPUnit's runner loads Composer's
     * autoloader, and so runs every autoload `files` entry, before any
     * bootstrap. A file Infection mutates that is loaded by then keeps its
     * original code in every mutant run, and each of its mutants escapes
     * whatever the tests assert (#155). The project's autoloader is loaded as
     * PHPUnit loads it (IncludedFilesProbeInterface) and what that included is
     * held against the files this run mutates (PreloadedSourceFinder): the
     * config's source directories less its excludes, and on a diff run only
     * $scope. Any such file crashes the lane before coverage is paid for, and
     * so does a probe that cannot say, since then no score could be trusted.
     *
     * @param array<array-key, mixed> $source   the `source` of the config Infection runs with
     * @param string                  ...$scope the files a diff run passes Infection; none for a full run
     */
    private function checkPreloadedSource(ToolContext $context, array $source, string ...$scope): ?ToolResultDto
    {
        $autoload = $context->config->paths->projectRoot . '/vendor/autoload.php';
        $loaded   = $this->includedFiles->includedFiles($context, $autoload);
        if (\is_string($loaded)) {
            $context->writeln(\sprintf("Infection: loading %s as PHPUnit's runner loads it, to check that no file Infection mutates is loaded before Infection can swap it for a mutant, failed: %s", $autoload, str_replace("\n", "\n" . self::INDENT, $loaded)));
            $context->writeln(self::INDENT . 'PHPUnit loads that autoloader before every test, so no mutant run can start until it loads.');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('the autoloader could not be loaded as PHPUnit loads it');
        }

        try {
            $found = $this->preloadedSource->find($this->strings($source['directories'] ?? null), $this->strings($source['excludes'] ?? null), $loaded, ...$scope);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $this->invalidExclude($context, $invalidArgumentException);
        }

        if ([] === $found) {
            return null;
        }

        $context->writeln(\sprintf("Infection: %d file(s) it would mutate are already loaded when PHPUnit's bootstrap starts, so none of their mutants can be killed:", \count($found)));
        foreach (\array_slice($found, 0, self::UNMAPPED_SHOWN) as $file) {
            $context->writeln(self::INDENT . $file);
        }

        if (\count($found) > self::UNMAPPED_SHOWN) {
            $context->writeln(\sprintf('%sand %d more', self::INDENT, \count($found) - self::UNMAPPED_SHOWN));
        }

        $context->writeln(self::INDENT . 'PHPUnit loads Composer\'s autoloader before any bootstrap, and Composer runs every autoload "files" entry then.');
        $context->writeln(self::INDENT . 'Infection swaps a file for its mutant only when the file is included after its own bootstrap starts, so these');
        $context->writeln(self::INDENT . 'keep their original code in every mutant run: each of their mutants escapes whatever the tests assert.');
        $context->writeln(self::INDENT . 'Load nothing Infection mutates from an autoload or autoload-dev "files" entry in composer.json, directly or');
        $context->writeln(self::INDENT . 'through a class it uses, as docs/tools/infection.md describes.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed(\sprintf('%d file(s) Infection mutates are loaded before it can swap them for mutants', \count($found)));
    }

    /** What Infection mutates cannot be worked out while an exclude does not compile, so no score could be trusted. */
    private function invalidExclude(ToolContext $context, InvalidArgumentException $invalidExclude): ToolResultDto
    {
        $context->writeln('Infection: ' . $invalidExclude->getMessage() . '.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed('an infection.json source exclude is not a valid regular expression');
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [];
    }

    /**
     * Infection counts a mutant as killed whenever the test process exits
     * non-zero, so a suite that cannot start under Infection's wrapper "kills"
     * every mutant, and --skip-initial-tests leaves nothing else to notice.
     * Returns a crash when Infection's JSON log shows that no test ran for any
     * killed mutant (VacuousKillDetector), when the log cannot be read, or when
     * a passing run wrote none. When some kills were made by a test and some
     * were not, a kill no test made is not evidence, so a passing run is held
     * to its floors ($minMsi, $minCoveredMsi) with those kills counted as not
     * detected: a crash when it falls below them, as the pass then rests on
     * them. Otherwise null, and the vacuous kills are named.
     */
    private function judgeKills(ToolContext $context, string $jsonLog, ProcessResultDto $result, int $minMsi, int $minCoveredMsi): ?ToolResultDto
    {
        if (!is_file($jsonLog)) {
            if (!$result->succeeded()) {
                return null;
            }

            $context->writeln(\sprintf('Infection: the run passed but wrote no JSON log at %s, so the lane cannot check that its kills were made by tests.', $jsonLog));
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('Infection wrote no JSON log to verify its kills');
        }

        try {
            $judgement = $this->vacuousKills->find(\Safe\file_get_contents($jsonLog));
        } catch (JsonException $jsonException) {
            $context->writeln(\sprintf('Infection: its JSON log %s could not be read (%s), so the lane cannot check that its kills were made by tests.', $jsonLog, $jsonException->getMessage()));
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::crashed('the Infection JSON log could not be read');
        }

        $vacuous = $judgement->vacuous;
        if ([] === $vacuous) {
            return null;
        }

        if (!$judgement->suiteNeverStarted()) {
            return $this->judgePartlyVacuous($context, $jsonLog, $result, $judgement, $minMsi, $minCoveredMsi);
        }

        $context->writeln(\sprintf('Infection: no test ran for any of the %d mutant(s) Infection counted as killed, so the scores above are not a measurement.', $judgement->judged));
        $context->writeln('           The test suite does not start under Infection (its generated PHPUnit config and bootstrap): make it start, as docs/tools/infection.md describes.');
        $context->writeln('           Or every mutant in this run is in code the test bootstrap itself runs, and stopped it: a full run (infectionDiffBase=full) tells the two apart.');
        $context->writeln('           ' . implode(',', array_map(static fn (VacuousKillDto $kill): string => $kill->mutant, \array_slice($vacuous, 0, self::UNMAPPED_SHOWN))) . (\count($vacuous) > self::UNMAPPED_SHOWN ? \sprintf(' and %d more', \count($vacuous) - self::UNMAPPED_SHOWN) : ''));
        $context->writeln('           The test output of the first:');
        foreach (explode("\n", $vacuous[0]->output) as $line) {
            $context->writeln('             ' . $line);
        }

        $context->writeln(self::EVERY_MUTANT . $jsonLog);
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed(\sprintf('No test ran for any of the %d mutant(s) Infection counted as killed', $judgement->judged));
    }

    /**
     * Some kills ran tests, so the suite starts under Infection. The others most
     * likely broke code the test bootstrap runs, but a suite that starts only
     * some of the time produces the same output, and the score cannot tell the
     * two apart. A failing run fails whatever they are; a passing run passes
     * only if its floors hold without them.
     */
    private function judgePartlyVacuous(ToolContext $context, string $jsonLog, ProcessResultDto $result, KillJudgementDto $judgement, int $minMsi, int $minCoveredMsi): ?ToolResultDto
    {
        $vacuous = $judgement->vacuous;
        $context->writeln(\sprintf('Infection: %d of %d killed mutant(s) stopped the test suite before any test ran, the first %s.', \count($vacuous), $judgement->judged, $vacuous[0]->mutant));
        if (!$result->succeeded()) {
            $context->writeln(self::EVERY_MUTANT . $jsonLog);

            return null;
        }

        $scores = \sprintf('           Without them the MSI is %s%% (floor %d%%) and the covered-code MSI %s%% (floor %d%%)', $judgement->msiWithoutVacuous(), $minMsi, $judgement->coveredMsiWithoutVacuous(), $minCoveredMsi);
        if ($judgement->floorsHoldWithoutVacuous($minMsi, $minCoveredMsi)) {
            $context->writeln($scores . ', both still at or above their floors.');
            $context->writeln('           The other kills ran tests, so the suite starts under Infection: these mutants most likely broke code the test bootstrap runs.');
            $context->writeln(self::EVERY_MUTANT . $jsonLog);

            return null;
        }

        $context->writeln($scores . ', not both at or above their floors, so the pass rests on kills no test made.');
        $context->writeln('           Either these mutants broke code the test bootstrap runs, which only a test that reaches that code another way can show,');
        $context->writeln('           or the suite starts only some of the time under Infection (a race in its bootstrap, a resource its threads share): their test output tells the two apart.');
        $context->writeln(self::EVERY_MUTANT . $jsonLog);
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::crashed(\sprintf('The MSI floors hold only by counting %d killed mutant(s) no test ran for', \count($vacuous)));
    }

    /**
     * Everything diff mode decides before coverage is paid for: the working
     * tree, the changed-file list, and whether a changed configuration file
     * forces the full run. Returns the lane's result when it ends here
     * (refused, git failed, nothing to mutate), an empty list for the full
     * run, otherwise the positional paths Infection mutates.
     *
     * @param array<array-key, mixed> $source the `source` of the config Infection runs with
     *
     * @return list<string>|ToolResultDto
     */
    private function resolveDiffScope(ToolContext $context, string $diffBase, bool $strict, array $source): array|ToolResultDto
    {
        $paths    = $context->config->paths;
        $triggers = $this->fullRunTriggers->paths(
            $paths->projectRoot,
            $paths->projectConfigDir,
            $context->configPath('infection.json'),
            $context->configPath('phpunit.xml'),
        );
        $uncommitted = $this->uncommittedChanges($context, $strict, ...$triggers);
        if ($uncommitted instanceof ToolResultDto) {
            return $uncommitted;
        }

        $diff = $this->git($context, ...$this->diffFilter->gitDiffArguments($diffBase, $paths->srcDir, $paths->testsDir, ...$triggers));
        if (!$diff->succeeded()) {
            $context->writeln(\sprintf("Infection: 'git diff' against base '%s' failed (%s) — cannot determine the changed files for diff mode.", $diffBase, $diff->describeExit()));
            $context->writeln("           Check that the base ref exists and shares history with HEAD (e.g. 'git fetch origin' first).");
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed('Infection diff mode: git diff failed');
        }

        $filter = $this->diffFilter->fromGitDiffOutput(
            $diff->stdout . $uncommitted,
            $paths->projectRoot,
            $paths->srcDir,
            $paths->testsDir,
            IgnoredPaths::of($context->config),
            $this->baseContent($context, $diffBase),
            ...$triggers,
        );
        if ([] !== $filter->configChanges) {
            $context->writeln(\sprintf(
                'Infection: full run — the change touches configuration every mutant depends on (%s), which a diff run cannot judge.',
                implode(',', array_unique($filter->configChanges)),
            ));

            return [];
        }

        if ([] !== $filter->commentOnly) {
            $context->writeln('Infection: diff mode — comment-only change, not mutated: ' . implode(',', $filter->commentOnly));
        }

        $this->reportUnmappedTests($context, ...$filter->unmappedTests);
        if ($filter->isEmpty()) {
            $context->writeln(\sprintf("Infection: diff mode — no PHP source change, and no changed test named after a source file, against '%s'; there are no new mutants to check. SKIPPING.", $diffBase));
            $context->writeln('           Nothing to mutate, so no coverage run is started.');

            return ToolResultDto::skipped('no PHP source changes to mutate');
        }

        $filter = $this->inSourceScope($context, $source, $filter);
        if ($filter instanceof ToolResultDto) {
            return $filter;
        }

        foreach ($filter->mirrored as $mirrored => $test) {
            $context->writeln(\sprintf('Infection: diff mode — %s is in scope because its test %s changed.', $mirrored, $test));
        }

        $context->writeln(\sprintf('Infection: diff mode — mutating %d file(s): %s', \count($filter->positionalPaths), $filter->display()));

        return $filter->positionalPaths;
    }

    /**
     * The diff's files that Infection collects from the source of the config
     * it runs with (InfectionSourceScope). Handed only excluded files,
     * Infection mutates nothing, exits 0 and writes no JSON log, which
     * judgeKills() must take for a run it cannot verify (#270); a path under
     * no source directory it takes for a test path. So every other file is
     * named with why it is outside, and with none left the lane skips before
     * coverage is paid for.
     *
     * @param array<array-key, mixed> $source the `source` of the config Infection runs with
     */
    private function inSourceScope(ToolContext $context, array $source, InfectionDiffFilterDto $filter): InfectionDiffFilterDto|ToolResultDto
    {
        $directories = $this->strings($source['directories'] ?? null);
        $excludes    = $this->strings($source['excludes'] ?? null);
        $paths       = [];
        $relatives   = [];
        $outside     = [];
        try {
            /** @var array<array-key, string> $byRelative */
            $byRelative = array_combine($filter->relativePaths, $filter->positionalPaths);
            foreach ($byRelative as $key => $absolute) {
                $relative = (string)$key;
                $reason   = $this->sourceScope->outside($absolute, $directories, ...$excludes);
                if (null === $reason) {
                    $paths[]     = $absolute;
                    $relatives[] = $relative;
                } else {
                    $outside[] = \sprintf('%s%s (%s)', self::INDENT, $relative, $reason);
                }
            }
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $this->invalidExclude($context, $invalidArgumentException);
        }

        if ([] !== $outside) {
            $context->writeln(\sprintf('Infection: diff mode — %d changed file(s) are outside the source infection.json gives Infection, so they are not mutated:', \count($outside)));
            $context->writeln(implode("\n", $outside));
        }

        if ([] === $paths) {
            $context->writeln("Infection: diff mode — nothing the change touches is in Infection's source scope; there are no new mutants to check. SKIPPING.");

            return ToolResultDto::skipped("no changed file is in Infection's source scope");
        }

        return new InfectionDiffFilterDto($paths, $relatives, array_intersect_key($filter->mirrored, array_flip($relatives)));
    }

    /**
     * A changed file's content at the merge base the three-dot diff compares
     * against, by project-relative path; null when git cannot produce it, so
     * the file is mutated rather than assumed unchanged. The merge base is
     * resolved once, on the first file that needs it.
     *
     * @return Closure(string): ?string
     */
    private function baseContent(ToolContext $context, string $diffBase): Closure
    {
        $mergeBase = null;

        return function (string $path) use ($context, $diffBase, &$mergeBase): ?string {
            if (null === $mergeBase) {
                $resolved  = $this->git($context, 'merge-base', $diffBase, 'HEAD');
                $mergeBase = $resolved->succeeded() ? trim($resolved->stdout) : '';
            }

            if ('' === $mergeBase) {
                return null;
            }

            $show = $this->git($context, 'show', $mergeBase . ':./' . $path);

            return $show->succeeded() ? $show->stdout : null;
        };
    }

    /** Changed test-directory files that name no source: what they cover is not mutated, and the run says so. */
    private function reportUnmappedTests(ToolContext $context, string ...$unmapped): void
    {
        if ([] === $unmapped) {
            return;
        }

        $shown = \array_slice($unmapped, 0, self::UNMAPPED_SHOWN);
        $more  = \count($unmapped) - \count($shown);
        $context->writeln(\sprintf(
            'Infection: diff mode — %d changed test-directory file(s) are named after no source file, so the source they cover is NOT mutated by this run: %s%s. infectionDiffBase=full mutates everything.',
            \count($unmapped),
            implode(',', $shown),
            $more > 0 ? \sprintf(' and %d more', $more) : '',
        ));
    }

    /**
     * Uncommitted work under the source, tests and configuration paths, as
     * `-z --name-status` records to append to the committed diff. An explicit
     * base refuses it: that verdict must be reproducible from history. Auto
     * mode, the default, must neither fail a local run nor silently leave the
     * work out, so it mutates the files as they are on disk and names every one
     * in a warning. Dirt elsewhere cannot affect mutation results and is ignored.
     */
    private function uncommittedChanges(ToolContext $context, bool $strict, string ...$configPaths): string|ToolResultDto
    {
        $paths  = $context->config->paths;
        $status = $this->git($context, 'status', '--porcelain=v1', '-z', '--untracked-files=all', '--', $paths->srcDir, $paths->testsDir, ...array_values($configPaths));
        if (!$status->succeeded()) {
            $context->writeln("Infection: diff mode — 'git status' failed; cannot verify the working tree is clean.");
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed('Infection diff mode: git status failed');
        }

        if ([] === $this->statusPaths($status->stdout)) {
            return '';
        }

        $prefix = $this->git($context, 'rev-parse', '--show-prefix');
        if (!$prefix->succeeded()) {
            $context->writeln("Infection: diff mode — 'git rev-parse --show-prefix' failed; cannot place the uncommitted files relative to the project.");
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed('Infection diff mode: git rev-parse failed');
        }

        $projectStatus = $this->diffFilter->withoutPrefix($status->stdout, rtrim($prefix->stdout, "\n"));
        $dirty         = $this->statusPaths($projectStatus);
        if (!$strict) {
            $context->writeln('Infection: auto diff mode — WARNING: uncommitted edits are in scope and mutated as they are on disk, so this verdict is not reproducible from committed history: ' . implode(',', $dirty));
            $context->writeln('           Commit them (a WIP commit is fine) for a result that matches what CI will see.');

            return $this->diffFilter->nameStatusFromGitStatus($projectStatus);
        }

        $context->writeln('Infection: diff mode REFUSED — uncommitted changes under the source, tests or configuration paths:');
        $context->writeln('           ' . implode(',', $dirty));
        $context->writeln('           A dirty-tree diff run can silently under-report (mutants for the uncommitted');
        $context->writeln('           code may never be generated), producing a false green. Commit the work first');
        $context->writeln('           (a WIP commit is fine), then re-run the diff lane against the committed state.');
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('Infection diff mode refused: dirty src/tests tree');
    }

    /**
     * Reuse the coverage the phpunit lane produced this run, or generate it
     * fresh (single-tool run, or nothing on disk). Returns the failure result
     * when generation fails, null when coverage is ready.
     */
    private function ensureCoverage(ToolContext $context, string $coverageXmlDir, string $logsDir): ?ToolResultDto
    {
        $config = $context->config;
        if (null === $config->singleTool && is_dir($coverageXmlDir) && !$this->isEmptyDirectory($coverageXmlDir)) {
            $context->writeln(\sprintf('Infection: reusing the coverage produced by the phpunit step this run (%s).', $coverageXmlDir));

            return null;
        }

        $context->writeln(\sprintf('Infection: generating fresh coverage (%s) before mutation testing.', $config->coverageDriver->label()));
        $context->writeln('           (this also proves the suite is green, which lets Infection skip its initial run)');
        DirectoryTree::remove($coverageXmlDir);

        if (!is_dir($logsDir)) {
            \Safe\mkdir($logsDir, 0o777, true);
        }

        $paths  = $config->paths;
        $result = $context->php->withCoverage(
            $config->coverageDriver,
            $paths->binDir . '/phpunit',
            ['-c', $context->configPath('phpunit.xml'), '--coverage-xml', $coverageXmlDir, '--log-junit', $logsDir . '/phpunit.junit.xml'],
            $paths->projectRoot,
            timeout: ProcessSpecDto::TEST_SUITE_TIMEOUT_SECONDS,
        );
        if ($result->succeeded()) {
            return null;
        }

        $context->writeln(\sprintf('Infection: coverage generation FAILED (phpunit %s) — the test suite is not green, so mutation testing cannot proceed.', $result->describeExit()));
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed(\sprintf('Infection (coverage generation) failed (phpunit %s)', $result->describeExit()));
    }

    /**
     * The paths `git status --porcelain=v1 -z` lists, a rename or copy by its
     * new path (the record after it is the old one).
     *
     * @return list<string>
     */
    private function statusPaths(string $gitStatusOutput): array
    {
        $tokens = explode("\0", $gitStatusOutput);
        $count  = \count($tokens);
        $found  = [];
        for ($index = 0; $index < $count; ++$index) {
            if (\strlen($tokens[$index]) < 4) {
                continue;
            }

            $found[] = substr($tokens[$index], 3);
            if (str_contains('RC', ltrim(substr($tokens[$index], 0, 2))[0])) {
                ++$index;
            }
        }

        return $found;
    }

    private function git(ToolContext $context, string ...$args): ProcessResultDto
    {
        return $context->processes->run(new ProcessSpecDto(['git', ...array_values($args)], $context->config->paths->projectRoot, streamOutput: false));
    }

    private function isEmptyDirectory(string $dir): bool
    {
        return array_all(\Safe\scandir($dir), static fn ($entry): bool => !(\is_string($entry) && '.' !== $entry && '..' !== $entry));
    }
}
