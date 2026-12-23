<?php

declare(strict_types=1);

namespace PhpQaCiFixture\UnboundedStartedProcess;

use Symfony\Component\Process\Process;

/**
 * Seeds the shapes that sit close to a finding: handles that share a name or a method with a started
 * one, constructions that only resemble a Process, and the ways a `timeout` leader can be spelt.
 */
final class NearMisses
{
    private ?Process $listing = null;

    private ?Process $server = null;

    private ?Process $remote = null;

    private ?Timer $timer = null;

    public function buildsAWorkerItRunsInTheForeground(): void
    {
        $worker = new Process(['ls']);
        $worker->run();
    }

    public function startsAnotherHandleOfTheSameName(Timer $worker): void
    {
        $worker->start();
    }

    public function startsAnotherVariable(Timer $timer): void
    {
        $listing = new Process(['ls']);
        $listing->run();
        $timer->start();
    }

    public function startsAnotherProperty(): void
    {
        $this->listing = new Process(['ls']);
        $this->listing->run();
        $this->timer->start();
    }

    public function startsALocalNamedLikeAProperty(Timer $server): void
    {
        $this->server = new Process(['ls']);
        $server->start();
    }

    public function buildsOnAnotherObject(self $other): void
    {
        $other->remote = new Process(['sleep', '600']);
        $this->remote->start();
    }

    public function handlesNamedAtRunTime(string $name): void
    {
        $this->{$name} = new Process(['sleep', '600']);
        $this->{$name}->start();
        $$name = new Process(['sleep', '600']);
        $$name->start();
        $servers[$name] = new Process(['sleep', '600']);
        $servers[$name]->start();
    }

    public function looksLikeAConstructionButIsNotOne(object $factory, string $name): void
    {
        $prepared = Process::prepare(['sleep', '600']);
        $prepared->start();
        $made = $factory->fromShellCommandline('sleep 600');
        $made->start();
        $dynamic = Process::{$name}('sleep 600');
        $dynamic->start();
        $anything = new $name(['sleep', '600']);
        $anything->start();
        $callable = Process::fromShellCommandline(...);
        $callable->start();
    }

    public function callsSomethingElseBeforeStarting(): void
    {
        $seconds = '600';
        $server  = new Process(['sleep', $seconds]);
        $server->setTimeout(5);
        $server->start();
    }

    public function chainsTwoStarts(): void
    {
        new Process(['sleep', '600'])->start();
        new Process(['sleep', '601'])->start();
    }

    public function chainsThenStartsAVariable(): void
    {
        $server = new Process(['sleep', '600']);
        new Process(['timeout', '1', 'true'])->start();
        $server->start();
    }

    public function givesTheConstructorAShellLine(): void
    {
        $server = new Process('timeout 120 sleep 600');
        $server->start();
    }

    public function givesAShellLineFromAVariable(string $line): void
    {
        $server = Process::fromShellCommandline($line);
        $server->start();
    }

    public function givesNoCommand(): void
    {
        $server = new Process(env: []);
        $server->start();
    }

    public function givesAnEmptyCommand(): void
    {
        $server = new Process([]);
        $server->start();
    }

    public function givesADurationFromAVariable(int $seconds): void
    {
        $server = new Process(['timeout', (string)$seconds, 'sleep', '600']);
        $server->start();
    }

    public function shellKillAfterBeforeNoLimit(): void
    {
        $server = Process::fromShellCommandline('timeout -k 5 0 sleep 600');
        $server->start();
    }

    public function shellKillAfterOfZeroBeforeALimit(): void
    {
        $server = Process::fromShellCommandline('timeout -k 0 120 sleep 600');
        $server->start();
    }

    public function shellSignalBeforeALimit(): void
    {
        $server = Process::fromShellCommandline('timeout -s KILL 5 sleep 600');
        $server->start();
    }

    public function shellLineThatGoesOnAfterTheBound(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true && sleep 600');
        $server->start();
    }

    public function shellLineWithASecondCommand(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true; sleep 600');
        $server->start();
    }

    public function shellLinePipedOn(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true | sleep 600');
        $server->start();
    }

    public function shellLineWithASecondLine(): void
    {
        $server = Process::fromShellCommandline("timeout 5 true\nsleep 600");
        $server->start();
    }

    public function shellLineThatRedirects(): void
    {
        $server = Process::fromShellCommandline('timeout 120 sleep 600 >log 2>&1');
        $server->start();
        $closed = Process::fromShellCommandline('timeout 120 sleep 600 0<&-');
        $closed->start();
    }

    public function shellLineWithSpaceAroundIt(): void
    {
        $server = Process::fromShellCommandline("  /usr/bin/timeout 1.5m sleep 600\n");
        $server->start();
    }

    public function shellDurationFromTheEnvironment(): void
    {
        $server = Process::fromShellCommandline('timeout $LIMIT sleep 600');
        $server->start();
    }

    public function shellDurationEndingInAVariable(): void
    {
        $server = Process::fromShellCommandline('timeout 5$UNIT sleep 600');
        $server->start();
    }

    public function shellDurationStartingWithAVariable(): void
    {
        $server = Process::fromShellCommandline('timeout $TENS0 sleep 600');
        $server->start();
    }

    public function shellDurationThatIsQuotedZero(): void
    {
        $server = Process::fromShellCommandline('timeout "0" sleep 600');
        $server->start();
    }

    public function shellTimeoutAlone(): void
    {
        $server = Process::fromShellCommandline('timeout');
        $server->start();
    }

    public function shellCommandSubstitution(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true $(sleep 600)');
        $server->start();
    }

    public function shellBackticks(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true `sleep 600`');
        $server->start();
    }

    public function shellProcessSubstitutionIn(): void
    {
        $server = Process::fromShellCommandline('timeout 5 cat <(sleep 600)');
        $server->start();
    }

    public function shellProcessSubstitutionOut(): void
    {
        $server = Process::fromShellCommandline('timeout 5 tee >(sleep 600)');
        $server->start();
    }

    public function shellArithmeticIsReadAsASubstitution(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true $((1 + 1))');
        $server->start();
    }

    public function shellAmpersandBeforeARedirect(): void
    {
        $server = Process::fromShellCommandline('timeout 5 true &>log sleep 600');
        $server->start();
    }

    public function shellVariablesAsArguments(): void
    {
        $server = Process::fromShellCommandline('timeout 120 php -S $ADDRESS ${ROUTER} "${:ROOT}"');
        $server->start();
    }

    public function ledByTheHomebrewName(): void
    {
        $server = new Process(['gtimeout', '120', 'sleep', '600']);
        $server->start();
        Process::fromShellCommandline('/opt/homebrew/bin/gtimeout 120 sleep 600')->start();
    }
}
