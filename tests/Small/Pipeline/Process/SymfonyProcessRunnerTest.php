<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Process;

use Closure;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Pipeline\Process\Dto\SignalledChildDto;
use LTS\PHPQA\Pipeline\Process\ProcessTree;
use LTS\PHPQA\Pipeline\Process\RunningProcesses;
use LTS\PHPQA\Pipeline\Process\SignalledChildren;
use LTS\PHPQA\Pipeline\Process\SymfonyProcessRunner;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * @internal
 */
#[CoversClass(SymfonyProcessRunner::class)]
#[UsesClass(SignalledChildren::class)]
#[UsesClass(SignalledChildDto::class)]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
#[UsesClass(ProcessSpecDto::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(RunningProcesses::class)]
#[UsesClass(ProcessTree::class)]
#[Small]
final class SymfonyProcessRunnerTest extends TestCase
{
    private const array HANG = [\PHP_BINARY, '-d', 'display_errors=stderr', '-r', 'sleep(30);'];

    private const string XDEBUG_MODE = 'XDEBUG_MODE';

    private const string PRINT_MODE = 'echo getenv("XDEBUG_MODE");';

    private const string OFF = 'off';

    private const string COVERAGE = 'coverage';

    private const string DISPLAY_ERRORS = 'display_errors=stderr';

    // Built by the child, so the echoed command line does not contain it.
    private const string READY = 'rrr';

    // Newlines included: a pseudo-terminal would turn each into \r\n.
    private const string INTERLEAVE = 'echo "o1\n"; fflush(STDOUT); usleep(100000); fwrite(STDERR, "e1\n"); usleep(100000); echo "o2\n"; exit(3);';

    private const string WAIT_THEN_FINISH = 'echo str_repeat("r", 3), "\n"; fflush(STDOUT); sleep(5); echo "done";';

    private const string IGNORE_SIGTERM_THEN_WAIT = 'pcntl_signal(SIGTERM, SIG_IGN); echo str_repeat("r", 3), "\n"; fflush(STDOUT); sleep(5);';

    // A child that kills itself with SIGTERM: the shell is the child, and `$$` is its own pid.
    private const array KILL_SELF = ['/bin/sh', '-c', 'kill -TERM $$'];

    // A child that exits 139 itself, as a shell does when the command it ran crashed with SIGSEGV.
    private const array RELAY_SEGFAULT = ['/bin/sh', '-c', 'exit 139'];

    #[Test]
    public function aChildThatNamesNoXdebugModeGetsOffWhateverTheParentHas(): void
    {
        $env = SymfonyProcessRunner::childEnvironment([self::XDEBUG_MODE => self::COVERAGE, 'FOO' => 'bar'], []);

        self::assertSame(self::OFF, $env[self::XDEBUG_MODE]);
        self::assertSame('bar', $env['FOO']);
    }

    #[Test]
    public function aChildThatNamesAnXdebugModeKeepsIt(): void
    {
        $env = SymfonyProcessRunner::childEnvironment([self::XDEBUG_MODE => self::OFF], [self::XDEBUG_MODE => self::COVERAGE]);

        self::assertSame(self::COVERAGE, $env[self::XDEBUG_MODE]);
    }

    #[Test]
    public function aRealChildWithNoEnvironmentOfItsOwnSeesXdebugOff(): void
    {
        $result = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())
            ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::PRINT_MODE], \Safe\getcwd(), streamOutput: false))
        ;

        self::assertSame(self::OFF, trim($result->output));
    }

    #[Test]
    public function aRealChildAskingForCoverageSeesCoverage(): void
    {
        $result = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())
            ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::PRINT_MODE], \Safe\getcwd(), [self::XDEBUG_MODE => self::COVERAGE], streamOutput: false))
        ;

        // A live Xdebug may print the JIT warning ahead of the answer; the answer is the last word.
        self::assertStringEndsWith(self::COVERAGE, trim($result->output));
    }

    /** The command line first, so a log shows what ran, then the child's output exactly as it arrived. */
    #[Test]
    public function itEchoesTheCommandThenStreamsTheChildsOutputRaw(): void
    {
        $output = new BufferedOutput();
        $spec   = new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', 'echo "a"; fflush(STDOUT); usleep(100000); fwrite(STDERR, "b");'], \Safe\getcwd());

        new SymfonyProcessRunner($output, new RunningProcesses())->run($spec);

        self::assertSame('++ ' . $spec->commandLine() . "\nab", $output->fetch());
    }

    /** Every chunk of both streams is captured, through plain pipes, and stdout on its own beside them. */
    #[Test]
    public function itCapturesEveryChunkOfBothStreamsAndStdoutAlone(): void
    {
        $result = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())
            ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::INTERLEAVE], \Safe\getcwd(), streamOutput: false))
        ;

        // Across the two pipes the order depends on scheduling, so the combined capture is compared as a set of lines.
        $lines = explode("\n", rtrim($result->output, "\n"));
        sort($lines);
        self::assertSame(['e1', 'o1', 'o2'], $lines);
        self::assertSame("o1\no2\n", $result->stdout);
        self::assertSame(3, $result->exitCode);
    }

    /** A low-priority child runs under `nice -n 19`, with its own arguments passed through intact. */
    #[Test]
    public function aLowPriorityChildRunsNicedAndAnOrdinaryOneDoesNot(): void
    {
        $runner = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses());
        $print  = [\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', 'echo pcntl_getpriority();'];

        self::assertSame('19', $runner->run(new ProcessSpecDto($print, \Safe\getcwd(), streamOutput: false, lowPriority: true))->stdout);
        self::assertSame((string)\Safe\pcntl_getpriority(), $runner->run(new ProcessSpecDto($print, \Safe\getcwd(), streamOutput: false))->stdout);
    }

    /**
     * The same, seen through a stand-in `nice` that prints its arguments: under Infection the test
     * process already runs at 19, where a niced child and an ordinary one report the same priority.
     */
    #[Test]
    public function onlyALowPriorityChildIsHandedToNiceWithItsArgumentsIntact(): void
    {
        $path = getenv('PATH');
        self::assertIsString($path);
        $bin = TempDir::create('fake-nice');

        try {
            \Safe\chmod($bin->write('nice', "#!/bin/sh\nprintf '%s|' \"\$@\"\n"), 0o755);
            // The executable is looked up on this process's PATH, not on the child's environment.
            \Safe\putenv('PATH=' . $bin->path . ':' . $path);
            $runner = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses());
            $print  = [\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', 'echo "plain";'];

            self::assertSame('-n|19|' . \PHP_BINARY . '|-d|' . self::DISPLAY_ERRORS . '|-r|echo "plain";|', $runner->run(new ProcessSpecDto($print, \Safe\getcwd(), streamOutput: false, lowPriority: true))->stdout);
            self::assertSame('plain', $runner->run(new ProcessSpecDto($print, \Safe\getcwd(), streamOutput: false))->stdout);
        } finally {
            \Safe\putenv('PATH=' . $path);
            $bin->remove();
        }
    }

    /**
     * A child a signal killed is a result, not Symfony's ProcessSignaledException: exit 128 + the
     * signal, the signal on the result and in the record a lane is judged by, and a line naming the
     * command and the signal. The stand-in kills itself with SIGTERM, never SIGSEGV, which would
     * leave a core dump; `nice` execs its command, so the low-priority child is killed the same way.
     */
    #[Test]
    #[TestWith([false], 'ordinary')]
    #[TestWith([true], 'low priority')]
    public function aChildASignalKillsIsAResultAndIsRecorded(bool $lowPriority): void
    {
        $output    = new BufferedOutput();
        $signalled = new SignalledChildren();
        $spec      = new ProcessSpecDto(self::KILL_SELF, \Safe\getcwd(), streamOutput: false, lowPriority: $lowPriority);

        $result = new SymfonyProcessRunner($output, new RunningProcesses(), $signalled)->run($spec);

        self::assertSame(143, $result->exitCode);
        self::assertSame(\SIGTERM, $result->signal);
        self::assertEquals([new SignalledChildDto($spec->commandLine(), \SIGTERM)], $signalled->take());
        self::assertSame(\sprintf("++ %s\n!! %s\n", $spec->commandLine(), $this->killedLine($spec)), $output->fetch());
    }

    /** With no record to put it in, the runner refuses to pass the child off as a result, and names it. */
    #[Test]
    public function withoutARecordAChildASignalKillsThrowsNamingTheCommandAndTheSignal(): void
    {
        $spec = new ProcessSpecDto(self::KILL_SELF, \Safe\getcwd(), streamOutput: false);

        try {
            new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())->run($spec);
            self::fail('a signalled child must not pass for a result nobody judges');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($this->killedLine($spec), $runtimeException->getMessage());
            self::assertSame(0, $runtimeException->getCode());
            self::assertInstanceOf(ProcessSignaledException::class, $runtimeException->getPrevious());
        }
    }

    /**
     * A child that exits 139 itself reports a segmentation fault below it: a shell whose command
     * crashed, or a tool that re-ran itself and relays its copy's crash. It is recorded as one, so
     * the lane that ran it halts the run as for a child the signal killed, but its result carries
     * no signal, since none killed it.
     */
    #[Test]
    public function aChildThatExitsWithASegfaultsCodeIsRecordedAsOne(): void
    {
        $output    = new BufferedOutput();
        $signalled = new SignalledChildren();
        $spec      = new ProcessSpecDto(self::RELAY_SEGFAULT, \Safe\getcwd(), streamOutput: false);

        $result = new SymfonyProcessRunner($output, new RunningProcesses(), $signalled)->run($spec);

        self::assertSame(139, $result->exitCode);
        self::assertNull($result->signal);
        self::assertEquals([new SignalledChildDto($spec->commandLine(), \SIGSEGV, exitedItself: true)], $signalled->take());
        self::assertSame(
            \sprintf("++ %s\n!! `%s` ended with %s\n", $spec->commandLine(), $spec->commandLine(), \LTS\PHPQA\ComposerPlugin\ChildExit::describeExitedItself(139)),
            $output->fetch(),
        );
    }

    /** With no record, an exit code is the caller's to read, 139 included: only a signal kill throws. */
    #[Test]
    public function withoutARecordASegfaultsExitCodeIsAResult(): void
    {
        $result = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())
            ->run(new ProcessSpecDto(self::RELAY_SEGFAULT, \Safe\getcwd(), streamOutput: false))
        ;

        self::assertSame(139, $result->exitCode);
        self::assertNull($result->signal);
    }

    /** A child still running at its limit is stopped, and is a failure with a name rather than silence. */
    #[Test]
    public function aChildPastItsTimeLimitIsStoppedAndRecorded(): void
    {
        $output    = new BufferedOutput();
        $signalled = new SignalledChildren();
        $spec      = new ProcessSpecDto(self::HANG, \Safe\getcwd(), timeout: 0.2, streamOutput: false);

        $result = new SymfonyProcessRunner($output, new RunningProcesses(), $signalled)->run($spec);

        self::assertSame(137, $result->exitCode);
        self::assertTrue($result->timedOut);
        self::assertEquals([new SignalledChildDto($spec->commandLine(), \SIGKILL, timeLimit: 0.2)], $signalled->take());
        self::assertStringContainsString('was still running after its time limit of 0.2 seconds', $output->fetch());
    }

    #[Test]
    public function withoutARecordAChildPastItsTimeLimitThrowsNamingIt(): void
    {
        $spec = new ProcessSpecDto(self::HANG, \Safe\getcwd(), timeout: 0.2, streamOutput: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('time limit');

        new SymfonyProcessRunner(new NullOutput(), new RunningProcesses())->run($spec);
    }

    /** A caller with its own answer for a slow command gets the exception, and no lane is marked crashed. */
    #[Test]
    public function aCallerThatHandlesTheTimeoutGetsTheExceptionAndNothingIsRecorded(): void
    {
        $signalled = new SignalledChildren();
        $spec      = new ProcessSpecDto(self::HANG, \Safe\getcwd(), timeout: 0.2, streamOutput: false, callerHandlesTimeout: true);

        try {
            new SymfonyProcessRunner(new NullOutput(), new RunningProcesses(), $signalled)->run($spec);
            self::fail('the caller must hear of the timeout');
        } catch (ProcessTimedOutException $processTimedOutException) {
            self::assertSame(0.2, $processTimedOutException->getExceededTimeout());
            self::assertSame([], $signalled->take());
        }
    }

    /** A command whose caller names no limit still has one. */
    #[Test]
    public function aCommandIsBoundedByDefault(): void
    {
        self::assertSame(3600.0, new ProcessSpecDto(self::HANG, \Safe\getcwd())->timeout);
    }

    /** A child that exits with any other code, one above 128 included, is no crash. */
    #[Test]
    public function aChildThatExitsIsNotRecorded(): void
    {
        $signalled = new SignalledChildren();

        $result = new SymfonyProcessRunner(new NullOutput(), new RunningProcesses(), $signalled)
            ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', 'exit(143);'], \Safe\getcwd(), streamOutput: false))
        ;

        self::assertSame(143, $result->exitCode);
        self::assertNull($result->signal);
        self::assertSame([], $signalled->take());
    }

    /** While it runs, the child is registered, so an interrupt arriving mid-run can stop it. */
    #[Test]
    public function aRunningChildIsRegisteredSoAnInterruptCanStopIt(): void
    {
        $running = new RunningProcesses();
        $stopped = null;
        $output  = new class(static function (string $message) use ($running, &$stopped): void {
            if (null === $stopped && str_contains($message, self::READY)) {
                $stopped = $running->stopAll(5.0);
            }
        }) extends BufferedOutput {
            public function __construct(private readonly Closure $onWrite)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                ($this->onWrite)($message);
                parent::doWrite($message, $newline);
            }
        };

        $signalled = new SignalledChildren();
        $result    = new SymfonyProcessRunner($output, $running, $signalled)
            ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::WAIT_THEN_FINISH], \Safe\getcwd(), timeout: 30.0))
        ;

        self::assertSame(1, $stopped, 'the child was registered while it ran');
        self::assertStringNotContainsString('done', $result->output, 'stopping it ended the child before it finished');
        self::assertSame([], $signalled->take(), 'a child the run stopped itself is no crash');
    }

    /** A run that ends by throwing still deregisters its child, and stops it: nothing outlives the run. */
    #[Test]
    public function aRunThatThrowsLeavesNothingRegistered(): void
    {
        $running = new RunningProcesses();
        $output  = new class(self::READY) extends BufferedOutput {
            public function __construct(private readonly string $failOn)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                if (str_contains($message, $this->failOn)) {
                    throw new RuntimeException('the console went away');
                }

                parent::doWrite($message, $newline);
            }
        };

        try {
            new SymfonyProcessRunner($output, $running)
                ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::WAIT_THEN_FINISH], \Safe\getcwd(), timeout: 30.0))
            ;
            self::fail('the failed write must propagate');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('the console went away', $runtimeException->getMessage());
        }

        self::assertSame(0, $running->stopAll(0.0), 'nothing is left registered once the run has ended');

        $tree = new ProcessTree();
        self::assertSame([], array_values(array_filter($tree->descendantsOf(\Safe\getmypid()), $tree->isAlive(...))), 'the child was stopped, not left running unregistered');
    }

    /**
     * The run has already failed, so the child it abandons is killed at once: a
     * child that ignores SIGTERM is not waited for.
     */
    #[Test]
    public function aRunThatThrowsKillsItsChildWithoutWaiting(): void
    {
        $output = new class(self::READY) extends BufferedOutput {
            public ?float $thrownAt = null;

            public function __construct(private readonly string $failOn)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                if (str_contains($message, $this->failOn)) {
                    $this->thrownAt = microtime(true);

                    throw new RuntimeException('the console went away');
                }

                parent::doWrite($message, $newline);
            }
        };

        try {
            new SymfonyProcessRunner($output, new RunningProcesses())
                ->run(new ProcessSpecDto([\PHP_BINARY, '-d', self::DISPLAY_ERRORS, '-r', self::IGNORE_SIGTERM_THEN_WAIT], \Safe\getcwd(), timeout: 30.0))
            ;
            self::fail('the failed write must propagate');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('the console went away', $runtimeException->getMessage());
        }

        self::assertNotNull($output->thrownAt);
        self::assertLessThan(0.5, microtime(true) - $output->thrownAt, 'the child was killed, not given a grace period');
        $tree = new ProcessTree();
        self::assertSame([], array_values(array_filter($tree->descendantsOf(\Safe\getmypid()), $tree->isAlive(...))), 'and it is gone');
    }

    private function killedLine(ProcessSpecDto $spec): string
    {
        return \sprintf('`%s` ended with exit code 143, killed by signal 15 (SIGTERM)', $spec->commandLine());
    }
}
