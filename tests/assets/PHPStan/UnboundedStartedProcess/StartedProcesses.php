<?php

declare(strict_types=1);

namespace PhpQaCiFixture\UnboundedStartedProcess;

use Symfony\Component\Process\Process;

/**
 * Seeds the cases the rule is proved on: a Process started in the background whose command nothing
 * bounds if the starter is killed, and the shapes that are not that.
 */
final class StartedProcesses
{
    private ?Process $unbounded = null;

    private ?Process $bounded = null;

    public function unboundedServer(int $port): void
    {
        $server = new Process([\PHP_BINARY, '-S', '127.0.0.1:' . $port, 'router.php']);
        $server->start();
        $server->stop(1);
    }

    public function unboundedFromAVariable(): void
    {
        $command = ['sleep', '600'];
        $worker  = new Process($command);
        $worker->start();
        $worker->stop(1);
    }

    public function boundedServer(int $port): void
    {
        $server = new Process(['timeout', '--kill-after=2', '120', \PHP_BINARY, '-S', '127.0.0.1:' . $port, 'router.php']);
        $server->start();
        $server->stop(1);
    }

    public function runsToTheEnd(): void
    {
        $listing = new Process(['ls', '-l']);
        $listing->run();
    }

    public function neverStarted(): Process
    {
        return new Process(['php', '-v']);
    }

    public function anotherClassNamedProcess(): void
    {
        $process = new \ArrayObject([\PHP_BINARY, '-S']);
        $process->count();
    }

    public function timeoutOfZeroIsNoBound(): void
    {
        $server = new Process(['timeout', '0', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function shellLineWithNoBound(): void
    {
        $server = Process::fromShellCommandline('php -S 127.0.0.1:1 router.php');
        $server->start();
    }

    public function shellLineWithABound(): void
    {
        $server = Process::fromShellCommandline('timeout 120 php -S 127.0.0.1:1 router.php');
        $server->start();
    }

    public function buildsAnUnboundedServerForAnotherMethod(): void
    {
        $this->unbounded = new Process([\PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
    }

    public function startsTheUnboundedServerBuiltElsewhere(): void
    {
        $this->unbounded->start();
    }

    public function buildsABoundedServerForAnotherMethod(): void
    {
        $this->bounded = new Process(['timeout', '120', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
    }

    public function startsTheBoundedServerBuiltElsewhere(): void
    {
        $this->bounded->start();
    }

    public function startOfSomethingElseDoesNotCountForAForegroundProcess(Timer $timer): void
    {
        $timer->start();
        $listing = new Process(['ls', '-l']);
        $listing->run();
    }

    public function anAbsoluteTimeoutIsABound(): void
    {
        $server = new Process(['/usr/bin/timeout', '120', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function aShellWrapperIsNotShownToBeBounded(): void
    {
        $server = new Process(['sh', '-c', 'timeout 120 php -S 127.0.0.1:1 router.php']);
        $server->start();
    }

    public function aBoundGivenByNameIsABound(): void
    {
        $server = new Process(env: [], command: ['timeout', '120', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function noBoundGivenByNameIsReported(): void
    {
        $server = new Process(env: [], command: [\PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function aChainedStartIsReported(): void
    {
        new Process([\PHP_BINARY, '-S', '127.0.0.1:1', 'router.php'])->start();
    }
}

trait StartsAnUnboundedServer
{
    public function startsInATrait(): void
    {
        $server = new Process([\PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }
}

final class Timer
{
    public function start(): void
    {
    }
}

final class TimeoutOptionValues
{
    public function aKillAfterValueIsNotTheDuration(): void
    {
        $server = new Process(['timeout', '-k', '0', '120', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function aSignalNameIsNotTheDuration(): void
    {
        $server = new Process(['timeout', '-s', 'KILL', '0', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }

    public function anAttachedKillAfterIsNotTheDuration(): void
    {
        $server = new Process(['timeout', '--kill-after=0', '120', \PHP_BINARY, '-S', '127.0.0.1:1', 'router.php']);
        $server->start();
    }
}
