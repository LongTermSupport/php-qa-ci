<?php

declare(strict_types=1);

namespace PhpQaCiFixture\UnboundedStartedProcess;

use Symfony\Component\Process\Process;

/**
 * Seeds the ways a construction reaches a `start()`: through a chain or an assignment, past a branch
 * or a loop, or not at all because the variable holds something else by then.
 */
final class ReachingStarts
{
    private ?Process $server = null;

    private ?Process $worker = null;

    public function chainedOnTheConstruction(): void
    {
        (new Process(['sleep', '600']))->setTimeout(null)->start();
    }

    public function chainedOnAVariable(): void
    {
        $server = new Process(['sleep', '600']);
        $server->setTimeout(null)->setIdleTimeout(null)->start();
    }

    public function chainedOnAProperty(): void
    {
        $this->server = new Process(['sleep', '600']);
        $this->server->setTimeout(null)->start();
    }

    public function assignedFromAChain(): void
    {
        $server = (new Process(['sleep', '600']))->setTimeout(null);
        $server->start();
    }

    public function reassignedToItsOwnChain(): void
    {
        $server = new Process(['sleep', '600']);
        $server = $server->setTimeout(null);
        $server = clone $server;
        $server->start();
    }

    public function coalescedOntoAProperty(): void
    {
        $this->worker ??= new Process(['sleep', '600']);
        $this->worker->start();
    }

    public function coalescedOntoAVariable(?Process $server): void
    {
        $server ??= new Process(['sleep', '600']);
        $server->start();
    }

    public function coalescedKeepsTheEarlierOne(): void
    {
        $server = new Process(['sleep', '600']);
        $server ??= new Process(['timeout', '1', 'true']);
        $server->start();
    }

    public function coalescedAndStartedAtOnce(): void
    {
        ($this->worker ??= new Process(['sleep', '600']))->start();
    }

    public function assignedAndStartedAtOnce(): void
    {
        ($server = new Process(['sleep', '600']))->start();
    }

    public function assignedTwiceAtOnce(): void
    {
        $first = $second = new Process(['sleep', '600']);
        $first->start();
    }

    public function startInAnyCase(): void
    {
        $server = new Process(['sleep', '600']);
        $server->START();
        Process::FromShellCommandLine('sleep 600')->Start();
    }

    public function reassignedToSomethingElse(Timer $timer): void
    {
        $server = new Process(['ls']);
        $server->run();
        $server = $timer;
        $server->start();
    }

    public function reassignedToABoundedOne(): void
    {
        $server = new Process(['ls']);
        $server->run();
        $server = new Process(['timeout', '120', 'sleep', '600']);
        $server->start();
    }

    public function startedBeforeTheVariableIsReused(Timer $server): void
    {
        $server->start();
        $server = new Process(['ls']);
        $server->run();
    }

    public function reassignedByReference(Timer $timer): void
    {
        $server = new Process(['ls']);
        $server->run();
        $server = &$timer;
        $server->start();
    }

    /** @param list<Timer> $timers */
    public function reusedByAForeach(array $timers): void
    {
        $server = new Process(['ls']);
        $server->run();
        foreach ($timers as $server) {
            $server->start();
        }
    }

    public function reusedByAClosureParameter(): \Closure
    {
        $server = new Process(['ls']);
        $server->run();

        return static function (Timer $server): void {
            $server->start();
        };
    }

    public function reusedByAnArrowParameter(): \Closure
    {
        $server = new Process(['ls']);
        $server->run();

        return static fn (Timer $server) => $server->start();
    }

    public function capturedByAClosure(): \Closure
    {
        $server = new Process(['sleep', '600']);

        return static function () use ($server): void {
            $server->start();
        };
    }

    public function replacedInOneBranchOnly(bool $short): void
    {
        $server = new Process(['sleep', '600']);
        if ($short) {
            $server = new Process(['timeout', '1', 'true']);
        }
        $server->start();
    }

    public function builtInEitherBranch(bool $long): void
    {
        if ($long) {
            $server = new Process(['sleep', '600']);
        } else {
            $server = new Process(['timeout', '1', 'true']);
        }
        $server->start();
    }

    public function replacedInTheOtherBranch(bool $short): void
    {
        $server = new Process(['sleep', '600']);
        if ($short) {
            $server = new Process(['timeout', '1', 'true']);
        } else {
            $server->start();
        }
    }

    public function replacedInATernary(bool $short): void
    {
        $server = new Process(['sleep', '600']);
        $short ? $server = new Process(['timeout', '1', 'true']) : null;
        $short && $server = new Process(['timeout', '2', 'true']);
        $server->start();
    }

    public function replacedOnEveryPathAfterABranch(bool $short): void
    {
        if ($short) {
            $server = new Process(['sleep', '600']);
        }
        $server = new Process(['timeout', '1', 'true']);
        $server->start();
    }

    public function rebuiltLaterInTheSameLoop(): void
    {
        $server = null;
        while (true) {
            $server?->stop();
            if (null !== $server) {
                $server->start();
            }
            $server = new Process(['sleep', '600']);
        }
    }

    public function replacedAtTheTopOfEveryPass(): void
    {
        for ($i = 0; $i < 2; ++$i) {
            $server = new Process(['timeout', '1', 'true']);
            $server->start();
            $server = new Process(['ls']);
            $server->run();
        }
    }

    public function replacedInAnOuterLoopOnly(): void
    {
        do {
            $server = new Process(['timeout', '1', 'true']);
            foreach ([1, 2] as $ignored) {
                $server->start();
            }
            $server = new Process(['sleep', '600']);
        } while (false);
    }

    public function laterInAnotherLoop(Timer $server): void
    {
        foreach ([1] as $ignored) {
            $server->start();
        }
        foreach ([1] as $ignored) {
            $server = new Process(['ls']);
            $server->run();
        }
    }

    public function integerZeroDuration(): void
    {
        $server = new Process(['timeout', 0, 'sleep', '600']);
        $server->start();
    }

    public function floatZeroDuration(): void
    {
        $server = new Process(['timeout', 0.0, 'sleep', '600']);
        $server->start();
    }

    public function integerDuration(): void
    {
        $server = new Process(['timeout', 120, 'sleep', '600']);
        $server->start();
    }

    public function fractionOnlyZero(): void
    {
        $server = new Process(['timeout', '.0', 'sleep', '600']);
        $server->start();
    }

    public function trailingPointZero(): void
    {
        $server = new Process(['timeout', '0.s', 'sleep', '600']);
        $server->start();
    }

    public function fractionThatIsNotZero(): void
    {
        $server = new Process(['timeout', '.5', 'sleep', '600']);
        $server->start();
    }

    public function abbreviatedKillAfter(): void
    {
        $server = new Process(['timeout', '--kill', '5', '0', 'sleep', '600']);
        $server->start();
    }

    public function abbreviatedSignal(): void
    {
        $server = new Process(['timeout', '--s', 'KILL', '0', 'sleep', '600']);
        $server->start();
    }

    public function bundledKillAfter(): void
    {
        $server = new Process(['timeout', '-vk', '5', '0', 'sleep', '600']);
        $server->start();
    }

    public function endOfOptions(): void
    {
        $server = new Process(['timeout', '--', '0', 'sleep', '600']);
        $server->start();
    }

    public function optionsThatTakeNoValue(): void
    {
        $server = new Process(['timeout', '--verbose', '--foreground', '-v', '--kill-after=5', '-k5', '120', '0']);
        $server->start();
    }

    public function replacedInOneIfAndStartedInAnother(bool $short, bool $run): void
    {
        $server = new Process(['sleep', '600']);
        if ($short) {
            $server = new Process(['timeout', '1', 'true']);
        }
        if ($run) {
            $server->start();
        }
    }

    public function aStaticStartIsNotAProcessOne(): void
    {
        $server = new Process(['ls']);
        $server->run();
        Timer::start();
    }

    public function aLongOptionThatTakesNoValue(): void
    {
        $server = new Process(['timeout', '--foreground', '0', 'sleep', '600']);
        $server->start();
    }

    public function aDurationThatIsNotALiteralOfItsOwn(): \Generator
    {
        $server = new Process(['timeout', yield 'seconds', 'sleep', '600']);
        $server->start();
    }

    /** @param list<Timer> $timers */
    public function reusedByANestedForeach(array $timers, bool $run): void
    {
        $server = new Process(['ls']);
        $server->run();
        if ($run) {
            foreach ($timers as $server) {
                $server->start();
            }
        }
    }

    public function reusedByANestedClosureParameter(bool $run): void
    {
        $server = new Process(['ls']);
        $server->run();
        if ($run) {
            (static function (Timer $server): void {
                $server->start();
            })(new Timer());
        }
    }

    public function anonymousClass(): object
    {
        return new class() {
            public function serve(): void
            {
                $server = new Process(['sleep', '600']);
                $server->start();
            }
        };
    }

    public function homebrewNameWithNoLimit(): void
    {
        $server = new Process(['gtimeout', '0', 'sleep', '600']);
        $server->start();
    }

    public function replacedInBothBranches(bool $short): void
    {
        $server = new Process(['sleep', '600']);
        $server->run();
        if ($short) {
            $server = new Process(['timeout', '1', 'true']);
        } else {
            $server = new Process(['timeout', '2', 'true']);
        }
        $server->start();
    }

    public function sameNameInAnEarlierClosure(Timer $server): void
    {
        (static function (): void {
            $server = new Process(['sleep', '600']);
            $server->run();
        })();
        $server->start();
    }

    public function reassignedInABranchThatReturns(bool $list): void
    {
        $server = new Process(['timeout', '120', 'sleep', '600']);
        if ($list) {
            $server = new Process(['ls']);
            $server->run();

            return;
        }
        $server->start();
    }
}
