<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\Filesystem\UnresolvablePath;
use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Agent\AgentStatusEnum;
use LTS\PHPQA\Pipeline\Agent\ArkitectJsonParser;
use LTS\PHPQA\Pipeline\Agent\ClassFileLocator;
use LTS\PHPQA\Pipeline\Agent\Dto\FileErrorDto;
use LTS\PHPQA\Pipeline\Agent\Dto\FileReportDto;
use LTS\PHPQA\Pipeline\Agent\Exception\UnreadableReportException;
use LTS\PHPQA\Pipeline\Agent\FileReportWriter;
use LTS\PHPQA\Pipeline\Agent\TerseReporter;
use LTS\PHPQA\Pipeline\Config\IgnoredPaths;
use LTS\PHPQA\Pipeline\Lane\PhpArkitect\ArkitectEnvironment;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;

/**
 * Architectural rules (class naming, namespace layering, dependency
 * direction) via the shipped phparkitect.phar. The paths to scan live inside
 * the entry config, so the resolved rule tiers, the detected source dir and
 * any project-declared exclude paths are handed to it through the
 * environment rather than argv. Exit 1 with a violation count means rule
 * violations; anything else that fails is a crash (bad config, unloadable
 * parent) that retrying cannot fix.
 *
 * @internal
 */
final readonly class PhpArkitectTool implements ToolInterface
{
    /** The stable identifier a failing run prints, resolved by `bin/rule-doc`. */
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.phpArkitect';

    /** The per-tool directory under `var/qa` holding both the log and the archive. */
    public const string LOG_DIR = 'phparkitect_logs';

    /** The human console transcript of the last run. */
    public const string LOG_FILE = 'phparkitect.log';

    /** The raw `--format=json` report of the last agent-mode run. */
    public const string JSON_FILE = 'phparkitect.json';

    /** The per-file agent-mode report tree under `var/qa`. */
    public const string REPORT_DIR = 'arch-file-reports';

    /**
     * Where a violation goes when its class cannot be traced to a file. Named
     * by rule rather than by class, so the one report gathers every class that
     * broke the same rule instead of scattering them.
     */
    public const string RULE_FALLBACK_DIR = '_rules';

    /**
     * The baseline phparkitect reads from its working directory whenever it exists.
     * The lane always passes `--skip-baseline`: what a baseline lists is reported as no
     * violation, which is a suppression outside the project record.
     */
    public const string BASELINE_FILE = 'phparkitect-baseline.json';

    /**
     * The list under {@see self::LOG_DIR} the shipped class set appends each file to whose
     * real path cannot be resolved, which the lane reports as skipped.
     */
    public const string UNRESOLVED_LIST = 'unresolved-paths.txt';

    /** The variable naming {@see self::UNRESOLVED_LIST} to the class set. */
    public const string UNRESOLVED_LIST_VARIABLE = 'PHPQACI_ARKITECT_UNRESOLVED_LIST';

    /** The phparkitect flag that stops it reading {@see self::BASELINE_FILE}. */
    private const string SKIP_BASELINE = '--skip-baseline';

    /** What the phar prints once a check that found violations has finished. */
    private const string VIOLATIONS_REPORTED = 'violations detected!';

    /** The summary of a check that gave no verdict, with how the phar ended. */
    private const string CRASHED = 'PHPArkitect crashed (%s)';

    /** How much of a rule text a fallback slug keeps; the texts run to a full sentence. */
    private const int SLUG_MAX_LENGTH = 80;

    public function name(): string
    {
        return 'phpArkitect';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $config = $context->config;
        if (!$config->useArkitect) {
            $context->writeln('PHPArkitect: disabled (useArkitect=0) — skipping.');

            return ToolResultDto::skipped('useArkitect=0');
        }

        $entryConfig = $context->configPath('phparkitect.php');
        if (!is_file($entryConfig)) {
            $context->writeln(\sprintf('PHPArkitect: no entry config resolved at %s — skipping.', $entryConfig));

            return ToolResultDto::skipped('no entry config');
        }

        $context->writeln('PHPArkitect: using config ' . $entryConfig);

        $paths  = $config->paths;
        $logDir = $context->logDir(self::LOG_DIR);

        $unhonoured = $this->ignoredSourcePathsTheEntryConfigWouldCheck($context, $entryConfig);
        if ([] !== $unhonoured) {
            $context->writeln(\sprintf('PHPArkitect: %s builds its own class set, so these ignored paths would still be checked:', $entryConfig));
            foreach ($unhonoured as $path) {
                $context->writeln('             ' . substr($path, \strlen(rtrim($paths->projectRoot, '/')) + 1));
            }

            $context->writeln(\sprintf('             Build it from the shipped factory instead: (require getenv(\'%s\'))($srcDir).', ArkitectEnvironment::CLASS_SET));
            $context->writeln('             templates/qaConfig-phparkitect.php shows the line. See docs/tools/phpArkitect.md.');
            $context->writeIdentifier(self::IDENTIFIER);

            return ToolResultDto::failed('the project entry config does not honour withIgnoredPaths()');
        }

        if (is_file($paths->projectRoot . '/' . self::BASELINE_FILE)) {
            $context->writeln(\sprintf('PHPArkitect: %s is not read. A baseline hides violations outside the project record:', self::BASELINE_FILE));
            $context->writeln('             fix what it lists, or record a deliberate exception in qaConfig/qa.php');
            $context->writeln('             (withArkitectExcludedPaths) or a project rule tier under qaConfig/. See docs/tools/phpArkitect.md.');
        }

        UnresolvablePath::forget($this->unresolvedList($context));
        if ($config->agentMode) {
            return $this->runAgent($context, $entryConfig);
        }

        $result = $context->php->withoutXdebug(
            $paths->pharDir . '/phparkitect.phar',
            [
                'check',
                '--config=' . $entryConfig,
                '--autoload=' . $paths->projectRoot . '/vendor/autoload.php',
                '--no-interaction',
                self::SKIP_BASELINE,
            ],
            $paths->projectRoot,
            $this->environment($context),
        );

        \Safe\file_put_contents($logDir . '/' . self::LOG_FILE, $result->output);
        $context->logs->archive('PHPArkitect', $logDir, self::LOG_FILE, null !== $config->specifiedPath, $config->pathsToCheck);
        $this->reportUnresolved($context);

        if ($result->succeeded()) {
            return ToolResultDto::passed();
        }

        // A check that gives up part way exits 1 too; only a finished one counts its violations.
        if ($result->exitCode > 1 || !str_contains($result->output, self::VIOLATIONS_REPORTED)) {
            $context->writeln('');
            $context->writeln(\sprintf('PHPArkitect crashed (%s) — this is an ERROR, not a rule violation.', $result->describeExit()));
            $context->writeln('Likely causes: an invalid phparkitect config, an unparseable source file, a bad');
            $context->writeln('ClassSet path, or a parent or interface the autoloader cannot load. Inspect the');
            $context->writeln('output above; retrying will not help.');
            $context->writeln("NOTE: an incomplete autoloader can also pass — the optional/symfony tiers' ancestry");
            $context->writeln('rules (IsA) may silently match nothing (a false green). If those rules seem to find');
            $context->writeln("no violations, make your classes autoloadable: run 'composer dump-autoload'.");
            $context->writeln('');

            return ToolResultDto::crashed(\sprintf(self::CRASHED, $result->describeExit()));
        }

        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed('PHPArkitect found rule violations');
    }

    /**
     * Agent mode: the same architecture check, reported for a machine.
     *
     * PHPArkitect matches rules against CLASSES and reports neither a path nor
     * a line, so each violating class is traced back to the file that declares
     * it through the class set. A class the set cannot place still has to be
     * reported, so it falls back to a report named for the rule it broke,
     * carrying the class name in the message.
     *
     * The whole tree is cleared first. `-p` does not reach this lane — the
     * paths live inside the entry config — so an agent-mode arch run is always
     * whole-project, and clearing everything is exactly the right scope.
     */
    private function runAgent(ToolContext $context, string $entryConfig): ToolResultDto
    {
        $config  = $context->config;
        $paths   = $config->paths;
        $writer  = new FileReportWriter($context->logDir(self::REPORT_DIR), $paths->projectRoot);
        $terse   = new TerseReporter($context->stdout);
        $logPath = $context->logDir(self::LOG_DIR) . '/' . self::JSON_FILE;
        $runAt   = time();

        $result = $context->php->withoutXdebug(
            $paths->pharDir . '/phparkitect.phar',
            [
                'check',
                '--config=' . $entryConfig,
                '--autoload=' . $paths->projectRoot . '/vendor/autoload.php',
                '--no-interaction',
                self::SKIP_BASELINE,
                '--format=json',
            ],
            $paths->projectRoot,
            $this->environment($context),
            streamOutput: false,
        );
        \Safe\file_put_contents($logPath, $result->stdout);
        $this->reportUnresolved($context);

        $writer->clearScope(null);

        if ($result->exitCode > 1) {
            return $this->agentCrash($writer, $terse, \sprintf(self::CRASHED, $result->describeExit()), $runAt, $logPath);
        }

        try {
            $parsed = new ArkitectJsonParser()->parse($result->stdout);
        } catch (UnreadableReportException $unreadableReportException) {
            return $this->agentCrash($writer, $terse, $unreadableReportException->getMessage(), $runAt, $logPath);
        }

        if (!$result->succeeded() && 0 === $parsed->violationCount()) {
            return $this->agentCrash($writer, $terse, \sprintf(self::CRASHED, $result->describeExit()), $runAt, $logPath);
        }

        $locator = new ClassFileLocator($paths->srcDir);
        /** @var array<array-key, list<FileErrorDto>> $byFile */
        $byFile = [];
        foreach ($parsed->classes as $fqcn => $violations) {
            $target = $locator->locate($fqcn) ?? $this->fallbackPath($violations[0]->message);
            foreach ($violations as $violation) {
                $byFile[$target][] = $this->attribute($violation, $fqcn, null !== $locator->locate($fqcn));
            }
        }

        foreach ($byFile as $target => $violations) {
            $writer->write(FileReportDto::forErrors($this->name(), (string)$target, $runAt, $logPath, ...$violations));
        }

        $status = AgentStatusEnum::forErrorCount($parsed->violationCount());
        $index  = $writer->writeIndex($this->name(), $status, $runAt);
        $terse->result($this->name(), $status, $parsed->violationCount(), \count($byFile), $index, 'violation');

        return AgentStatusEnum::Clean === $status ? ToolResultDto::passed() : ToolResultDto::failed('PHPArkitect found rule violations');
    }

    /**
     * A located violation keeps its message as PHPArkitect wrote it. An
     * unlocated one gains the class name, because the report it is going into
     * is named for the rule and would otherwise not say what broke it.
     */
    private function attribute(FileErrorDto $violation, string $fqcn, bool $located): FileErrorDto
    {
        return $located
            ? $violation
            : new FileErrorDto(null, $fqcn . ' ' . $violation->message, null, 'The class could not be traced to a file in the class set; this report is grouped by rule instead.');
    }

    /** `_rules/<slug>.json`, the slug derived from the rule text so the name is stable across runs. */
    private function fallbackPath(string $message): string
    {
        $words = [];
        foreach (\Safe\preg_split('/[^A-Za-z0-9]+/', strtolower($message), -1, \PREG_SPLIT_NO_EMPTY) as $word) {
            if (\is_string($word)) {
                $words[] = $word;
            }
        }

        // Rule texts carry their whole "because ..." clause, so the slug is
        // capped: a stable, readable name matters more than a complete one.
        return self::RULE_FALLBACK_DIR . '/' . substr(implode('-', $words), 0, self::SLUG_MAX_LENGTH);
    }

    /** The check did not produce a verdict. Recorded against the log, since no class is implicated. */
    private function agentCrash(FileReportWriter $writer, TerseReporter $terse, string $reason, int $runAt, string $logPath): ToolResultDto
    {
        $report = $writer->write(FileReportDto::crashed($this->name(), self::RULE_FALLBACK_DIR . '/crash', $runAt, $reason, $logPath));
        $writer->writeIndex($this->name(), AgentStatusEnum::Crashed, $runAt, $reason);
        $terse->crashed($this->name(), $reason, $report);

        return ToolResultDto::crashed($reason);
    }

    /**
     * What the entry config reads, built where `bin/arkitect-rule` builds it
     * too, so a probed rule is the rule this lane enforces.
     *
     * @return array<string, string>
     */
    private function environment(ToolContext $context): array
    {
        return [
            ...new ArkitectEnvironment()->variables(
                $context->configPaths,
                $context->config->paths->srcDir,
                IgnoredPaths::of($context->config),
                ...$context->config->arkitectExcludePaths,
            ),
            self::UNRESOLVED_LIST_VARIABLE => $this->unresolvedList($context),
        ];
    }

    private function unresolvedList(ToolContext $context): string
    {
        return $context->logDir(self::LOG_DIR) . '/' . self::UNRESOLVED_LIST;
    }

    /**
     * One line per file the class set dropped because its real path cannot be resolved,
     * so a skipped file is never silently unchecked. A project entry config that builds its
     * own class set drops nothing, and lists nothing.
     */
    private function reportUnresolved(ToolContext $context): void
    {
        foreach (UnresolvablePath::listedIn($this->unresolvedList($context)) as $file) {
            $context->writeln(UnresolvablePath::skipped('PHPArkitect', $file, $context->config->paths->projectRoot));
        }
    }

    /**
     * The ignored paths under the source dir, when the entry config is the
     * project's own and does not build its class set from the shipped factory.
     * Such a config was written before the factory existed, and arkitect would
     * check everything under those paths.
     *
     * @return list<string> absolute paths
     */
    private function ignoredSourcePathsTheEntryConfigWouldCheck(ToolContext $context, string $entryConfig): array
    {
        $paths = $context->config->paths;
        if (!str_starts_with($entryConfig, rtrim($paths->projectConfigDir, '/') . '/')
            || str_contains(\Safe\file_get_contents($entryConfig), ArkitectEnvironment::CLASS_SET)) {
            return [];
        }

        $srcDir = rtrim($paths->srcDir, '/');

        return array_values(array_filter(
            IgnoredPaths::of($context->config)->absolute,
            static fn (string $ignored): bool => $ignored === $srcDir || str_starts_with($ignored, $srcDir . '/'),
        ));
    }
}
