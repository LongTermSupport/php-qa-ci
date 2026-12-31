<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Runner;

use LTS\PHPQA\ComposerPlugin\ChildExit;
use LTS\PHPQA\Pipeline\Agent\AgentStatusEnum;
use LTS\PHPQA\Pipeline\Agent\TerseReporter;
use LTS\PHPQA\Pipeline\Config\PlatformEnum;
use LTS\PHPQA\Pipeline\Lock\Dto\LockInfoDto;
use LTS\PHPQA\Pipeline\Lock\RunLock;
use LTS\PHPQA\Pipeline\Process\Dto\SignalledChildDto;
use LTS\PHPQA\Pipeline\Process\SignalledChildren;
use LTS\PHPQA\Pipeline\Tool\Dto\PhaseDto;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolDefinitionDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Pipeline\Tool\ToolRegistry;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The run: preflight, lock, then either one tool, or the dependency freshness
 * check followed by the registry's phases in order, with the retry, aggregate and gate policies applied; hooks around
 * it; the lock released with the exit code.
 *
 * Fail-fast (writable) runs stop at the first failing tool. Aggregate
 * (read-only) runs let every tool run and report the failures together. A
 * segmentation fault in any lane halts either kind, and a child a signal
 * killed outside a lane (a start-up probe, a hook) stops the run.
 *
 * @internal
 */
final readonly class Pipeline
{
    /**
     * Contention is not a verdict on the code. A caller that cannot tell it
     * apart from exit 1 reports someone else's run as this project's defect,
     * which is what a consumer's editor hook did. 75 is the conventional
     * EX_TEMPFAIL: nothing is wrong, try again.
     */
    public const int EXIT_LOCK_CONTENDED = 75;

    /** The lane a full run starts with, before any phase. */
    private const string DEPENDENCY_FRESHNESS = 'dependencyFreshness';

    private TrackedTreeWatch $watch;

    public function __construct(
        private ToolRegistry $registry,
        private ToolExecutor $executor,
        private RunLock $lock,
        private HookRunner $hooks,
        private DirectoryPreparer $directories,
        private PharToolsVerifier $phars,
        private AggregateReport $aggregate,
        private OutputInterface $output,
        private string $hostname,
        private int $pid,
        private SignalledChildren $signalled = new SignalledChildren(),
        ?TrackedTreeInterface $trackedTree = null,
    ) {
        $this->watch = new TrackedTreeWatch($trackedTree, $output);
    }

    public function run(ToolContext $context): int
    {
        if ($this->haltsOnSignalledChild('while the run was being prepared')) {
            return 1;
        }

        $config = $context->config;
        $this->directories->prepare($config->paths);
        $this->phars->verify($config->paths->libraryRoot);
        $this->watch->begin($context);
        $this->hooks->runPre($context);
        if ($this->haltsOnSignalledChild('by the pre hook')) {
            return 1;
        }

        if ([] !== $this->reportTreeChange('the pre hook')) {
            return 1;
        }

        $lockTool = null === $config->singleTool ? 'full pipeline' : $config->singleTool;
        $lockPath = null === $config->specifiedPath ? 'whole project' : $config->specifiedPath;
        if (!$this->lock->acquire($lockTool, $lockPath, $this->hostname, $this->pid)) {
            return $config->agentMode ? $this->reportLockHeld($context, $lockTool) : self::EXIT_LOCK_CONTENDED;
        }

        $this->watch->rebase();

        // A lane that throws must not leave a holder record behind for the next
        // run to report. A signal never reaches this finally; RunInterruptHandler
        // releases the lock on that path.
        $exitCode = 1;

        try {
            $exitCode = $this->runLocked($context);
        } finally {
            $this->lock->release($exitCode);
        }

        return $exitCode;
    }

    private function runLocked(ToolContext $context): int
    {
        $config  = $context->config;
        $failed  = [];
        $retried = false;

        if ($config->agentMode && null !== $config->singleTool) {
            return $this->runAgentTool($context, $config->singleTool);
        }

        if (null !== $config->singleTool) {
            $definition = $this->registry->definition($config->singleTool);
            $this->banner(\sprintf('Running Single Tool: %s', $definition->name), '-');
            $phase = $definition->isPhaseRunner ? $this->phase($definition->phase) : null;
            $ok    = $phase instanceof PhaseDto
                ? $this->runPhase($context, $phase, $failed, $retried)
                : $this->runTools($context, $failed, $retried, false, $definition);

            return $this->finish($ok, $retried, $config->aggregate, ...$failed);
        }

        if (!$this->dependenciesAreFresh($context, $failed, $retried)) {
            return $this->finish(false, $retried, $config->aggregate, ...$failed);
        }

        foreach ($this->registry->phases() as $phase) {
            $this->banner($phase->banner, '=');
            if (!$this->runPhase($context, $phase, $failed, $retried)) {
                return $this->finish(false, $retried, $config->aggregate, ...$failed);
            }
        }

        if ($config->aggregate && !$this->aggregate->report(...$failed)) {
            return 1;
        }

        $this->successBanner();
        if ($this->executor->execute('phpcpd', $context)->segmentationFault) {
            $this->segmentationFaultHalt('phpcpd');

            return 1;
        }

        if ($this->treeChangedBy('the phpcpd lane', $failed)) {
            return 1;
        }

        $this->hooks->runPost($context);
        if ($this->haltsOnSignalledChild('by the post hook')) {
            return 1;
        }

        if ($this->treeChangedBy('the post hook', $failed)) {
            return 1;
        }

        $this->retryWarning($retried);

        return 0;
    }

    /**
     * Says which tracked files the step that just ended changed, if any, and records the run as failed
     * under one identifier however many steps did it.
     *
     * @param list<string> $failed
     *
     * @return bool whether the step changed a tracked file
     */
    private function treeChangedBy(string $step, array &$failed): bool
    {
        if ([] === $this->reportTreeChange($step)) {
            return false;
        }

        if (!\in_array(TrackedTreeWatch::IDENTIFIER, $failed, true)) {
            $failed[] = TrackedTreeWatch::IDENTIFIER;
        }

        return true;
    }

    /**
     * @return list<string> the tracked files the step changed
     */
    private function reportTreeChange(string $step): array
    {
        $changed = $this->watch->changedBy();
        if ([] === $changed) {
            return [];
        }

        $this->output->writeln('');
        $this->output->writeln(\sprintf('>>> %s FAILED — a read-only run left tracked files changed. Changed while %s ran:', TrackedTreeWatch::IDENTIFIER, $step));
        foreach ($changed as $file) {
            $this->output->writeln('      ' . $file);
        }

        $this->output->writeln(\sprintf('    A read-only run must leave the tracked files as it found them. `rule-doc %s` says how to find the writer.', TrackedTreeWatch::IDENTIFIER));
        $this->output->writeln('');

        return $changed;
    }

    /**
     * The full run's first step: there is no point checking code with a stale
     * toolchain, so a failure ends the run before any phase, in aggregate mode
     * too. A skipped check (freshness could not be determined) lets it carry
     * on; the lane has said so by name.
     *
     * @param list<string> $failed
     */
    private function dependenciesAreFresh(ToolContext $context, array &$failed, bool &$retried): bool
    {
        if (!$this->registry->accepts(self::DEPENDENCY_FRESHNESS)) {
            return true;
        }

        $execution   = $this->executor->execute(self::DEPENDENCY_FRESHNESS, $context);
        $retried     = $retried || $execution->retried;
        $treeChanged = $this->treeChangedBy(\sprintf('the %s lane', self::DEPENDENCY_FRESHNESS), $failed);
        if ($execution->result->isSuccess()) {
            return !$treeChanged || $context->config->aggregate;
        }

        $failed[] = self::DEPENDENCY_FRESHNESS;
        if ($execution->segmentationFault) {
            $this->segmentationFaultHalt(self::DEPENDENCY_FRESHNESS);
        }

        return false;
    }

    /**
     * A segmentation fault is never retried past, and nothing that runs after
     * one is trusted, so the run stops at once, aggregate or not.
     */
    private function segmentationFaultHalt(string $tool): void
    {
        $this->output->writeln('');
        $this->output->writeln(\sprintf('HALTED: %s crashed with a segmentation fault, so no further tool runs.', $tool));
        $this->output->writeln(\sprintf('A segmentation fault is never retried past or accepted in a passing run: debug it and report it where the crashing code lives, as %s describes.', ChildExit::segfaultGuide()));
        $this->output->writeln('');
    }

    /**
     * A child outside any lane (a start-up probe, a hook) that a signal killed,
     * or that exited 139 itself to relay a crash below it, was handed back as
     * an exit code its caller may have taken for an answer, so the run stops,
     * naming it as what it was.
     */
    private function haltsOnSignalledChild(string $where): bool
    {
        $children = $this->signalled->take();
        if ([] === $children) {
            return false;
        }

        $relayed = array_any($children, static fn (SignalledChildDto $child): bool => $child->exitedItself);
        $killed  = array_any($children, static fn (SignalledChildDto $child): bool => !$child->exitedItself);
        $how     = match (true) {
            array_all($children, static fn (SignalledChildDto $child): bool => null !== $child->timeLimit) => 'ran past its time limit',
            $killed && $relayed                                                                            => 'was killed by a signal or reported a crash below it',
            $relayed                                                                                       => 'reported a crash below it',
            default                                                                                        => 'was killed by a signal',
        };

        $this->output->writeln('');
        $this->output->writeln(\sprintf('HALTED: a process run %s %s, so the run stops here:', $where, $how));
        foreach ($children as $child) {
            $this->output->writeln('  ' . $child->describe());
        }

        return true;
    }

    /**
     * One lane, no banner, no retry, and the agent-mode exit code rather than
     * the pipeline's pass/fail pair. The lane writes its report and its terse
     * stdout; all that is left is to say which of the four outcomes it was in
     * a way a calling hook can branch on.
     *
     * The terse stdout is held until the lane returns. When a process the lane
     * ran crashed, the lane's own verdict rests on a tool that never finished,
     * so its lines are replaced by the crash: stdout never says clean beside
     * exit 3.
     */
    private function runAgentTool(ToolContext $context, string $tool): int
    {
        $terse     = new BufferedOutput();
        $execution = $this->executor->execute($tool, new ToolContext(
            config: $context->config,
            configPaths: $context->configPaths,
            processes: $context->processes,
            php: $context->php,
            logs: $context->logs,
            output: $context->output,
            stdout: $terse,
        ));
        if ($execution->childCrashed) {
            new TerseReporter($context->stdout)->childCrashed($tool, $execution->result->summary);
        } elseif (ToolOutcomeEnum::Skipped === $execution->result->outcome) {
            new TerseReporter($context->stdout)->skipped($tool, $execution->result->summary);
        } else {
            $context->stdout->write($terse->fetch(), false, OutputInterface::OUTPUT_RAW);
        }

        return match ($execution->result->outcome) {
            ToolOutcomeEnum::Crashed => AgentStatusEnum::Crashed->exitCode(),
            ToolOutcomeEnum::Failed  => AgentStatusEnum::Errors->exitCode(),
            default                  => AgentStatusEnum::Clean->exitCode(),
        };
    }

    /**
     * Another run holds the lock, so nothing was analysed. Agent mode says so
     * on stdout and with its own exit code, because the alternative — the
     * generic failure 1 with the explanation on a discarded decoration stream
     * — is indistinguishable from the file being full of errors.
     */
    private function reportLockHeld(ToolContext $context, string $tool): int
    {
        $holder = $this->lock->current();
        new TerseReporter($context->stdout)->lockHeld($tool, $holder instanceof LockInfoDto ? $holder->describe() : 'holder unknown');

        return AgentStatusEnum::LockHeld->exitCode();
    }

    private function phase(?string $name): ?PhaseDto
    {
        return array_find($this->registry->phases(), static fn (PhaseDto $phase): bool => $phase->name === $name);
    }

    /**
     * Every tool of one phase. A writable run repeats a phase that rewrites the
     * checked paths until a pass changes nothing; a pass that records a failure
     * ends the repeats, so an aggregate run reports each failure once.
     *
     * @param list<string> $failed
     *
     * @return bool false when a tool failed in fail-fast mode
     */
    private function runPhase(ToolContext $context, PhaseDto $phase, array &$failed, bool &$retried): bool
    {
        $config = $context->config;
        $tools  = $this->toolsFor($phase->name, $config->platform);
        if ($config->readOnly || !$phase->repeatsUntilSettled) {
            return $this->runTools($context, $failed, $retried, true, ...$tools);
        }

        $ok = true;
        new RepeatUntilSettled($this->output)->run(
            function () use ($context, &$failed, &$retried, &$ok, $tools): bool {
                $failures = \count($failed);
                $ok       = $this->runTools($context, $failed, $retried, true, ...$tools);

                return $ok && $failures === \count($failed);
            },
            $config->paths->projectRoot,
            ...$config->pathsToCheck,
        );

        return $ok;
    }

    /**
     * @param list<string> $failed
     *
     * @return bool false when a tool failed in fail-fast mode
     */
    private function runTools(ToolContext $context, array &$failed, bool &$retried, bool $gated, ToolDefinitionDto ...$tools): bool
    {
        $config = $context->config;
        foreach ($tools as $tool) {
            if ($gated && !$tool->gate->allows($config->quickTests, $config->infection->laneRuns())) {
                $this->output->writeln('');
                $this->output->writeln(\sprintf('Skipping %s (gate=%s, phpqaQuickTests=%d, useInfection=%d)', $tool->name, $tool->gate->name, (int)$config->quickTests, (int)$config->infection->enabled));
                $this->output->writeln('');

                continue;
            }

            if (null !== $tool->banner) {
                $this->banner($tool->banner, '-');
            }

            $execution   = $this->executor->execute($tool->name, $context);
            $retried     = $retried || $execution->retried;
            $treeChanged = $this->treeChangedBy(\sprintf('the %s lane', $tool->name), $failed);
            if ($execution->result->isSuccess()) {
                if ($treeChanged && !$config->aggregate) {
                    return false;
                }

                continue;
            }

            if ($execution->segmentationFault) {
                $failed[] = $tool->name;
                $this->segmentationFaultHalt($tool->name);

                return false;
            }

            if (!$config->aggregate) {
                return false;
            }

            $failed[] = $tool->name;
            $this->output->writeln('');
            $this->output->writeln(\sprintf('>>> %s FAILED — continuing (aggregate mode); see the summary at the end.', $tool->name));
            $this->output->writeln('');
        }

        return true;
    }

    /**
     * A phase's generic lanes followed by the platform's own (Symfony's twig
     * linter after the generic linting lanes).
     *
     * @return list<ToolDefinitionDto>
     */
    private function toolsFor(string $phase, PlatformEnum $platform): array
    {
        return [...$this->registry->toolsForPhase($phase), ...ToolRegistry::platformLanes($platform, $phase)];
    }

    private function finish(bool $ok, bool $retried, bool $aggregate, string ...$failed): int
    {
        if ($aggregate) {
            $ok = $this->aggregate->report(...$failed);
        }

        $this->retryWarning($retried);

        return $ok ? 0 : 1;
    }

    private function banner(string $title, string $underline): void
    {
        $this->output->writeln('');
        $this->output->writeln('');
        $this->output->writeln($title);
        $this->output->writeln(str_repeat($underline, max(24, \strlen($title))));
        $this->output->writeln('');
    }

    private function successBanner(): void
    {
        $this->output->writeln(<<<'BANNER'


            ###############################
            #                             #
            #      ALL TESTS PASSING      #
            #                             #
            #            _                #
            #           /(|               #
            #          (  :               #
            #         __\  \  _____       #
            #       (____)  `|            #
            #      (____)|   |            #
            #       (____).__|            #
            #        (___)__.|_____       #
            #                             #
            #                             #
            ###############################


            BANNER);
    }

    private function retryWarning(bool $retried): void
    {
        if (!$retried) {
            return;
        }

        $this->output->writeln('');
        $this->output->writeln('####################################################################');
        $this->output->writeln('WARNING - RAN WITH RETRIES');
        $this->output->writeln('As you have restarted steps in this run, run the whole process again to be sure everything is fine.');
        $this->output->writeln('####################################################################');
    }
}
