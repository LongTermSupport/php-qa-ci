<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\BranchProtection;

use LTS\PHPQA\BranchProtection\BranchProtectionSetup;
use LTS\PHPQA\ComposerPlugin\ChildExit;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto;
use LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto;
use LTS\PHPQA\Tests\Support\FakeProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** @internal */
#[CoversClass(BranchProtectionSetup::class)]
#[UsesClass(ChildExit::class)]
#[UsesClass(ProcessResultDto::class)]
#[UsesClass(ProcessSpecDto::class)]
#[Small]
final class BranchProtectionSetupTest extends TestCase
{
    private const string REPOSITORY = '{"nameWithOwner": "acme/app", "defaultBranchRef": {"name": "main"}}';

    private const string PROTECTION = 'repos/acme/app/branches/main/protection';

    private const string VIEW = 'gh repo view --json nameWithOwner,defaultBranchRef';

    private const string READ = 'gh api ' . self::PROTECTION;

    private const string POST = 'gh api --method POST ' . self::PROTECTION;

    private const string HARDEN = '--harden';

    private const string NAMED = '--branch';

    private const string HARDENED = <<<'JSON'
        {
            "required_status_checks": {"strict": false, "contexts": ["lint", "QA Pipeline"], "checks": []},
            "enforce_admins": {"enabled": true},
            "required_signatures": {"enabled": true},
            "required_pull_request_reviews": {"required_approving_review_count": 0}
        }
        JSON;

    private const string COMPLETE = '{"required_status_checks": {"checks": [{"context": "QA Pipeline"}, {"context": "QA Pipeline on arm64"}]}}';

    private FakeProcessRunner $processes;

    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->processes = new FakeProcessRunner();
        $this->output    = new BufferedOutput();
    }

    #[Test]
    public function aReRunOnAHardenedBranchOnlyAddsTheMissingCheck(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::HARDENED)->willSucceed();

        self::assertSame(0, $this->runSetup());
        self::assertSame(
            [self::VIEW, self::READ, self::POST . "/required_status_checks/contexts -f 'contexts[]=QA Pipeline on arm64'"],
            $this->processes->commandLines(),
        );
        self::assertStringContainsString('Added required status check(s): QA Pipeline on arm64', $this->output->fetch());
    }

    #[Test]
    public function aBranchThatHasTheChecksIsNotWrittenTo(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE);

        self::assertSame(0, $this->runSetup());
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
        self::assertStringContainsString('already requires', $this->output->fetch());
    }

    #[Test]
    public function hardeningTurnsOnWhatIsOffAndNothingElse(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE)->willSucceed()->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN));
        self::assertSame(
            [self::VIEW, self::READ, self::POST . '/enforce_admins', self::POST . '/required_signatures'],
            $this->processes->commandLines(),
        );
    }

    #[Test]
    public function hardeningAHardenedBranchWritesNothing(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::HARDENED)->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN, '--no-arm64'));
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
    }

    #[Test]
    public function aNamedBranchIsTheOneProtected(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE);

        self::assertSame(0, $this->runSetup(self::NAMED, 'release/1.0'));
        self::assertSame('gh api repos/acme/app/branches/release%2F1.0/protection', $this->processes->lastSpec()->commandLine());
    }

    /** GitHub takes a check only where checks are already required. */
    #[Test]
    public function aProtectedBranchThatRequiresNoChecksIsRefusedUnchanged(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed('{"enforce_admins": {"enabled": false}}');

        self::assertSame(1, $this->runSetup(self::HARDEN));
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
        self::assertStringContainsString('Require status checks to pass before merging', $this->output->fetch());
    }

    #[Test]
    public function anUnprotectedBranchIsGivenTheWholePolicy(): void
    {
        $payload = '';
        $this->unprotected()
            ->willRun(static function (ProcessSpecDto $spec) use (&$payload): ProcessResultDto {
                $payload = \Safe\file_get_contents($spec->command[\count($spec->command) - 1]);

                return new ProcessResultDto(0, '', '');
            })
            ->willSucceed()
        ;

        self::assertSame(0, $this->runSetup('--no-arm64'));
        self::assertSame(
            [
                'required_status_checks'           => ['strict' => true, 'contexts' => ['QA Pipeline']],
                'enforce_admins'                   => false,
                'required_pull_request_reviews'    => ['dismiss_stale_reviews' => true, 'required_approving_review_count' => 1],
                'restrictions'                     => null,
                'allow_force_pushes'               => false,
                'allow_deletions'                  => false,
                'required_conversation_resolution' => true,
            ],
            \Safe\json_decode($payload, true),
        );
        self::assertStringStartsWith('gh api --method PATCH repos/acme/app ', $this->processes->lastSpec()->commandLine());
    }

    #[Test]
    public function aFreshHardenedBranchAlsoRequiresSignedCommits(): void
    {
        $this->unprotected()->willSucceed()->willSucceed()->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN));
        self::assertContains(self::POST . '/required_signatures', $this->processes->commandLines());
    }

    #[Test]
    public function aRefusedSigningRequirementStillSetsTheMergeSettings(): void
    {
        $this->unprotected()->willSucceed()->willFail(1, 'Signatures unavailable')->willSucceed();

        self::assertSame(1, $this->runSetup(self::HARDEN));
        self::assertStringStartsWith('gh api --method PATCH repos/acme/app ', $this->processes->lastSpec()->commandLine());
    }

    #[Test]
    public function protectingAnotherBranchLeavesTheRepositorySettingsAlone(): void
    {
        $this->unprotected()->willSucceed();

        self::assertSame(0, $this->runSetup(self::NAMED, 'next'));
        self::assertStringStartsWith('gh api --method PUT repos/acme/app/branches/next/protection ', $this->processes->lastSpec()->commandLine());
    }

    #[Test]
    public function repositorySettingsThatCannotBeChangedAreReported(): void
    {
        $this->unprotected()->willSucceed()->willFail(1, 'Must have admin rights');

        self::assertSame(1, $this->runSetup());
        self::assertStringContainsString('Must have admin rights', $this->output->fetch());
    }

    #[Test]
    public function aPolicyThatIsRefusedStopsTheRun(): void
    {
        $this->unprotected()->willFail(1, 'Upgrade to GitHub Pro');

        self::assertSame(1, $this->runSetup());
        self::assertStringContainsString('Upgrade to GitHub Pro', $this->output->fetch());
    }

    #[Test]
    public function protectionThatCannotBeReadIsNotTakenForNone(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willFail(1, 'gh: Not Found (HTTP 404)');

        self::assertSame(1, $this->runSetup());
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
    }

    #[Test]
    public function aCheckThatCannotBeAddedFailsTheRun(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::HARDENED)->willFail(1, 'Resource not accessible');

        self::assertSame(1, $this->runSetup());
        self::assertStringContainsString('Resource not accessible', $this->output->fetch());
    }

    #[Test]
    public function outsideARepositoryNothingIsRead(): void
    {
        $this->processes->willFail(1, 'not a git repository');

        self::assertSame(1, $this->runSetup());
        self::assertStringContainsString('not a git repository', $this->output->fetch());
    }

    #[Test]
    #[DataProvider('badArguments')]
    public function aBadArgumentRunsNothing(string ...$arguments): void
    {
        self::assertSame(1, $this->runSetup(...$arguments));
        self::assertSame([], $this->processes->commandLines());
        self::assertStringContainsString('Usage:', $this->output->fetch());
    }

    /** @return iterable<string, list<string>> */
    public static function badArguments(): iterable
    {
        yield 'unknown' => ['--force'];
        yield 'a branch flag with no name' => [self::NAMED];
    }

    private function unprotected(): FakeProcessRunner
    {
        return $this->processes->willSucceed(self::REPOSITORY)->willFail(1, 'gh: Branch not protected (HTTP 404)');
    }

    private function runSetup(string ...$arguments): int
    {
        return new BranchProtectionSetup($this->processes, $this->output, __DIR__)->run(...$arguments);
    }
}
