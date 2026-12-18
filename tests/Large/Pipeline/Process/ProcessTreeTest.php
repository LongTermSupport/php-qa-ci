<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Pipeline\Process;

use InvalidArgumentException;
use LTS\PHPQA\Pipeline\Process\ProcessTree;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Real processes read from the real /proc.
 *
 * @internal
 */
#[CoversClass(ProcessTree::class)]
#[Large]
final class ProcessTreeTest extends TestCase
{
    private ?Process $parent = null;

    private ?TempDir $tempDir = null;

    protected function tearDown(): void
    {
        $this->tempDir?->remove();

        $pid = $this->parent?->getPid();
        if (null !== $pid) {
            foreach (new ProcessTree()->descendantsOf($pid) as $descendant) {
                \Safe\posix_kill($descendant, \SIGKILL);
            }
        }

        $this->parent?->stop(0);
    }

    /**
     * Symfony reports a finished process's pid as null, and (int) null is 0:
     * the parent of init. Its descendants are every process on the host, and
     * a caller that went on to signal them would take the machine down with
     * the run.
     */
    #[Test]
    public function theRootOfTheProcessTableIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProcessTree()->descendantsOf(0);
    }

    #[Test]
    public function initIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProcessTree()->descendantsOf(1);
    }

    #[Test]
    public function theDescendantsOfAProcessAreFoundAtEveryDepth(): void
    {
        [$parent, $reported] = $this->parentWithDescendants();

        $descendants = new ProcessTree()->descendantsOf((int)$parent->getPid());

        foreach ($reported as $pid) {
            self::assertContains($pid, $descendants);
        }

        self::assertNotContains($parent->getPid(), $descendants, 'a process is not its own descendant');
    }

    #[Test]
    public function aProcessWithNoChildrenHasNoDescendants(): void
    {
        $this->parent = $this->bounded('sleep', '60');
        $this->parent->start();

        $tree     = new ProcessTree();
        $deadline = microtime(true) + 10;
        do {
            $sleepers = $tree->descendantsOf((int)$this->parent->getPid());
            usleep(10_000);
        } while ([] === $sleepers && microtime(true) < $deadline);

        self::assertCount(1, $sleepers, 'the timeout wrapper has the one sleep below it');
        self::assertSame([], $tree->descendantsOf($sleepers[0]));
    }

    #[Test]
    public function aRunningProcessIsAliveAndAFinishedOneIsNot(): void
    {
        $finished = $this->bounded('true');
        try {
            $finished->start();
            $finishedPid = (int)$finished->getPid();
            $finished->wait();
        } finally {
            $finished->stop(0);
        }

        $this->parent = $this->bounded('sleep', '60');
        $this->parent->start();

        $tree = new ProcessTree();

        self::assertTrue($tree->isAlive((int)$this->parent->getPid()));
        self::assertFalse($tree->isAlive($finishedPid), 'exited and reaped');
    }

    /**
     * The child waits for a marker file, so its pid is read while it is still running:
     * getPid() goes through proc_get_status(), which would reap a child that had already
     * exited, and it never becomes a zombie (#54). Once the pid is in hand the marker
     * releases it, and nothing calls into the Process until the assertions are done.
     */
    #[Test]
    public function anExitedButUnreapedProcessIsNotAlive(): void
    {
        $this->tempDir = TempDir::create('process-tree');
        $marker        = $this->tempDir->path . '/release';
        $this->parent  = $this->bounded('sh', '-c', 'while [ ! -e "$1" ]; do sleep 0.01; done', 'sh', $marker);
        $this->parent->start();

        $pid = (int)$this->parent->getPid();
        self::assertGreaterThan(1, $pid, 'the child is still waiting for the marker, so it has a pid');
        \Safe\touch($marker);
        $tree = new ProcessTree();

        $deadline = microtime(true) + 10;
        while (!$this->isZombie($pid) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        self::assertTrue($this->isZombie($pid), 'nothing has reaped it yet, so it is a zombie');
        self::assertFalse($tree->isAlive($pid));
    }

    /**
     * A shell with a `sleep` child and a grandchild `sleep` (under a second
     * shell), each reporting its pid.
     *
     * @return array{Process, list<int>}
     */
    private function parentWithDescendants(): array
    {
        $this->parent = $this->bounded('sh', '-c', 'sh -c "sleep 60 & echo \$!; wait" & sleep 60 & echo $!; wait');
        $this->parent->start();

        $deadline = microtime(true) + 10;
        do {
            $pids = array_values(array_map(intval(...), array_filter(explode("\n", $this->parent->getOutput()), static fn (string $line): bool => '' !== $line)));
            if (2 === \count($pids)) {
                return [$this->parent, $pids];
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        self::fail('the descendants never reported their pids: ' . $this->parent->getOutput());
    }

    /** A child that the operating system ends after two minutes, whatever became of the test that started it. */
    private function bounded(string ...$command): Process
    {
        return new Process(['timeout', '--kill-after=2', '120', ...$command]);
    }

    private function isZombie(int $pid): bool
    {
        $stat = '/proc/' . $pid . '/stat';

        return is_file($stat) && str_contains(\Safe\file_get_contents($stat), ') Z ');
    }
}
