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
use RuntimeException;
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

    private const string MERGE_ONLY = 'gh api --method PATCH repos/acme/app -F delete_branch_on_merge=true -F allow_squash_merge=false -F allow_merge_commit=true -F allow_rebase_merge=false';

    private const string HARDEN = '--harden';

    private const string NAMED = '--branch';

    private const string NO_ARM64 = '--no-arm64';

    private const string SIGNING = self::POST . '/required_signatures';

    private const string HARDENED = <<<'JSON'
        {
            "required_status_checks": {"strict": false, "contexts": ["lint", "QA Pipeline"], "checks": []},
            "enforce_admins": {"enabled": true},
            "required_signatures": {"enabled": true},
            "required_pull_request_reviews": {"required_approving_review_count": 0}
        }
        JSON;

    private const string COMPLETE = '{"required_status_checks": {"checks": [{"context": "QA Pipeline"}, {"context": "QA Pipeline on arm64"}]}}';

    private const string ALREADY = 'The branch already requires: QA Pipeline, QA Pipeline on arm64';

    private const string LEFT = 'Every other setting is left as it was.';

    private const string FRESH = 'Protected the branch, which had no protection.';

    private const string MERGED = 'Set the repository to merge commits only, deleting merged branches.';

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
        $this->assertPrinted('Added required status check(s): QA Pipeline on arm64', self::LEFT);
    }

    #[Test]
    public function aBranchThatHasTheChecksIsNotWrittenTo(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE);

        self::assertSame(0, $this->runSetup());
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
        self::assertFalse($this->processes->lastSpec()->streamOutput);
        $this->assertPrinted(self::ALREADY, self::LEFT);
    }

    #[Test]
    public function hardeningTurnsOnWhatIsOffAndNothingElse(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE)->willSucceed()->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN));
        self::assertSame(
            [self::VIEW, self::READ, self::POST . '/enforce_admins', self::SIGNING],
            $this->processes->commandLines(),
        );
        $this->assertPrinted(self::ALREADY, 'Turned on enforce_admins', 'Turned on required_signatures', self::LEFT);
    }

    #[Test]
    public function aSettingThatIsOnIsPassedOverAndOneThatIsOffIsTurnedOn(): void
    {
        $current = '{"required_status_checks": {"contexts": ["QA Pipeline"]}, "enforce_admins": {"enabled": true}, "required_signatures": {"enabled": false}}';
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed($current)->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN, self::NO_ARM64));
        self::assertSame([self::VIEW, self::READ, self::SIGNING], $this->processes->commandLines());
    }

    #[Test]
    public function aHardeningSettingThatIsRefusedFailsTheRun(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::COMPLETE)->willFail(1, "Not allowed here\n");

        self::assertSame(1, $this->runSetup(self::HARDEN));
        $this->assertPrinted(self::ALREADY, 'Could not turn on enforce_admins (exit 1):', 'Not allowed here');
    }

    #[Test]
    public function hardeningAHardenedBranchWritesNothing(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::HARDENED);

        self::assertSame(0, $this->runSetup(self::HARDEN, self::NO_ARM64));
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
        $this->assertPrinted(
            'Nothing was changed. The branch is protected but requires no status checks, and GitHub adds one only where checks are required.',
            'Turn on "Require status checks to pass before merging" for the branch, then run this again.',
        );
    }

    #[Test]
    public function anUnprotectedBranchIsGivenTheWholePolicy(): void
    {
        $payload = '';
        $this->unprotected()
            ->willRun(static function (ProcessSpecDto $spec) use (&$payload): ProcessResultDto {
                $payload = \Safe\file_get_contents($spec->command[\count($spec->command) - 1]);

                return new ProcessResultDto(0, 'done', 'done');
            })
            ->willSucceed()
        ;

        self::assertSame(0, $this->runSetup(self::NO_ARM64));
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
        self::assertSame(self::MERGE_ONLY, $this->processes->lastSpec()->commandLine());
        $this->assertPrinted(self::FRESH, self::MERGED);
    }

    #[Test]
    public function thePayloadFileIsRemovedEvenWhenTheCallThrows(): void
    {
        $file = '';
        $this->unprotected()->willRun(static function (ProcessSpecDto $spec) use (&$file): ProcessResultDto {
            $file = $spec->command[\count($spec->command) - 1];

            throw new RuntimeException('interrupted');
        });

        try {
            $this->runSetup();
            self::fail('The failure of the call was swallowed.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('interrupted', $runtimeException->getMessage());
        }

        self::assertFileDoesNotExist($file);
    }

    #[Test]
    public function aFreshHardenedBranchAlsoRequiresSignedCommits(): void
    {
        $this->unprotected()->willSucceed()->willSucceed()->willSucceed();

        self::assertSame(0, $this->runSetup(self::HARDEN));
        self::assertContains(self::SIGNING, $this->processes->commandLines());
        $this->assertPrinted(self::FRESH, 'Turned on required_signatures', self::MERGED);
    }

    #[Test]
    public function aRefusedSigningRequirementStillSetsTheMergeSettings(): void
    {
        $this->unprotected()->willSucceed()->willFail(1, 'Signatures unavailable')->willSucceed();

        self::assertSame(1, $this->runSetup(self::HARDEN));
        self::assertSame(self::MERGE_ONLY, $this->processes->lastSpec()->commandLine());
        $this->assertPrinted(self::FRESH, 'Could not turn on required_signatures (exit 1):', 'Signatures unavailable', self::MERGED);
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
        $this->assertPrinted(
            self::FRESH,
            'The branch is protected, but the repository merge settings were not changed (exit 1):',
            'Must have admin rights',
            'Set them by hand in the repository settings: delete_branch_on_merge=true, allow_squash_merge=false, allow_merge_commit=true, allow_rebase_merge=false',
        );
    }

    #[Test]
    public function aPolicyThatIsRefusedStopsTheRun(): void
    {
        $this->unprotected()->willFail(1, 'Upgrade to GitHub Pro');

        self::assertSame(1, $this->runSetup());
        $this->assertPrinted('Could not protect the branch (exit 1):', 'Upgrade to GitHub Pro');
    }

    #[Test]
    public function protectionThatCannotBeReadIsNotTakenForNone(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willFail(1, 'gh: Not Found (HTTP 404)');

        self::assertSame(1, $this->runSetup());
        self::assertSame([self::VIEW, self::READ], $this->processes->commandLines());
        $this->assertPrinted('Could not read the branch protection (exit 1):', 'gh: Not Found (HTTP 404)');
    }

    #[Test]
    public function aCheckThatCannotBeAddedFailsTheRun(): void
    {
        $this->processes->willSucceed(self::REPOSITORY)->willSucceed(self::HARDENED)->willFail(1, 'Resource not accessible');

        self::assertSame(1, $this->runSetup());
        $this->assertPrinted('Could not add the required status checks (exit 1):', 'Resource not accessible');
    }

    #[Test]
    public function outsideARepositoryNothingIsRead(): void
    {
        $this->processes->willFail(1, 'not a git repository');

        self::assertSame(1, $this->runSetup());
        $this->assertPrinted('Could not identify the GitHub repository (exit 1):', 'not a git repository');
    }

    #[Test]
    public function anAnswerThatNamesNoBranchStopsTheRun(): void
    {
        $this->processes->willSucceed('{"nameWithOwner": "acme/app"}');

        self::assertSame(1, $this->runSetup());
        self::assertSame([self::VIEW], $this->processes->commandLines());
    }

    #[Test]
    public function anAnswerThatIsNotAnObjectIsNotReadAsAnEmptyOne(): void
    {
        $this->processes->willSucceed('"text"');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('gh answered with something other than a JSON object: "text"');

        $this->runSetup();
    }

    #[Test]
    #[DataProvider('badArguments')]
    public function aBadArgumentRunsNothing(string ...$arguments): void
    {
        self::assertSame(1, $this->runSetup(...$arguments));
        self::assertSame([], $this->processes->commandLines());
        $this->assertPrinted('Usage: setup-branch-protection.bash [--harden] [--branch <name>] [--no-arm64]');
    }

    /** @return iterable<string, list<string>> */
    public static function badArguments(): iterable
    {
        yield 'unknown' => ['--force'];
        yield 'a branch flag with no name' => [self::NAMED];
    }

    private function assertPrinted(string ...$lines): void
    {
        self::assertSame(implode(\PHP_EOL, $lines) . \PHP_EOL, $this->output->fetch());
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
