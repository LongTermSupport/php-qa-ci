<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\BranchNamePolicy;

use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitBranches;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The remote is asked for the default branch first: a clone's origin/HEAD is
 * set once and no fetch updates it.
 *
 * @internal
 */
#[CoversClass(GitBranches::class)]
#[CoversClass(DefaultBranchDto::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(ProcessSpecDto::class)]
#[Small]
final class GitBranchesTest extends TestCase
{
    private const string ASK_REMOTE = 'git ls-remote --symref origin HEAD';

    private FakeProcessRunner $processes;

    protected function setUp(): void
    {
        $this->processes = new FakeProcessRunner();
    }

    #[Test]
    public function theRemotesAnswerWinsOverTheLocalRef(): void
    {
        $this->processes->willSucceed("ref: refs/heads/php8.5\tHEAD\nabc\tHEAD\n");

        $answer = $this->branches()->defaultBranchAnswer();

        self::assertNotNull($answer);
        self::assertSame('php8.5', $answer->name);
        self::assertSame('origin', $answer->answeredBy);
        self::assertSame([self::ASK_REMOTE], $this->processes->commandLines(), 'the local ref is not read');

        $spec = $this->processes->lastSpec();
        self::assertSame(['GIT_TERMINAL_PROMPT' => '0'], $spec->env, 'a remote that wants a password is not waited on');
        self::assertSame(15.0, $spec->timeout);
        self::assertTrue($spec->callerHandlesTimeout);
        self::assertFalse($spec->streamOutput);
    }

    #[Test]
    public function aRemoteThatCannotBeAskedLeavesTheLocalRefAndSaysSo(): void
    {
        $this->processes->willFail(128)->willSucceed("refs/remotes/origin/php8.4\n");

        $answer = $this->branches()->defaultBranchAnswer();

        self::assertNotNull($answer);
        self::assertSame('php8.4', $answer->name);
        self::assertSame('the local origin/HEAD, which may be stale: origin could not be asked', $answer->answeredBy);
    }

    #[Test]
    public function aRemoteThatDoesNotAnswerInTimeLeavesTheLocalRef(): void
    {
        $this->processes->willRun(static fn (ProcessSpecDto $spec): ProcessResultDto => throw new ProcessTimedOutException(new Process($spec->command), ProcessTimedOutException::TYPE_GENERAL));
        $this->processes->willSucceed("refs/remotes/origin/php8.4\n");

        self::assertSame('php8.4', $this->branches()->defaultBranch());
    }

    #[Test]
    public function withNeitherThereIsNoAnswer(): void
    {
        $this->processes->willFail(128)->willFail(128);

        self::assertNull($this->branches()->defaultBranch());
    }

    private function branches(): GitBranches
    {
        return new GitBranches($this->processes, '/p');
    }
}
