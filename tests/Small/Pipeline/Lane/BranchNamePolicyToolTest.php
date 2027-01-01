<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\BranchNamePolicyConfig;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\BranchNamePolicyDecision;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\BranchPolicyConfigDto;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\BranchVerdictDto;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitBranches;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitHubEvent;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicyTool;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BranchNamePolicyTool::class)]
#[CoversClass(BranchNamePolicyDecision::class)]
#[CoversClass(BranchNamePolicyConfig::class)]
#[CoversClass(BranchPolicyConfigDto::class)]
#[CoversClass(BranchVerdictDto::class)]
#[CoversClass(GitBranches::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\Dto\DefaultBranchDto::class)]
#[UsesClass(GitHubEvent::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\Git\GitRepository::class)]
#[UsesClass(ToolOutcomeEnum::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[Small]
final class BranchNamePolicyToolTest extends TestCase
{
    private const string DEFAULT_BRANCH = 'main';

    private const string FEATURE = 'feature/';

    private const string ORIGIN_MAIN = "ref: refs/heads/main\tHEAD\nabc123\tHEAD\n";

    private const string GUIDANCE = <<<'TXT'

        ==============================================================================
        branchNamePolicy: DISALLOWED BRANCH
        ==============================================================================

        Current branch: %s

        Allowed prefixes:
            - feature/
            - bugfix/
            - chore/
            - hotfix/

        Rule:
            A PR represents a new feature or a bug fix, never a single plan.
            Plans land as commits on feature/bugfix branches.

        Full convention: vendor/lts/php-qa-ci/CLAUDE/branch-policy.md

        To extend the allow-list for this project (additive only), create qaConfig/branchNamePolicy.yaml with:
            extra_allowed_prefixes:
              - release/
            extra_exempt_branches:
              - integration


        TXT;

    private const string PLAN_GUIDANCE = <<<'TXT'
        ==============================================================================
        ‼  PLAN BRANCH DETECTED — STOP AND READ
        ==============================================================================

        You are on a plan/* branch. Plans are atomic pieces of work and MUST NOT be the unit of a PR.
        A feature/bugfix branch may carry zero or more plans, each landing as one (or more) commit(s).

        What to do:
          1. git checkout -b feature/your-feature-name   # or bugfix/, chore/, hotfix/
          2. Bring your plan commits onto the feature branch (cherry-pick or merge).
          3. Open the PR from the feature branch — never from plan/*.


        TXT;

    private const string IDENTIFIER_LINE = "\n🪪  phpqaci.branchNamePolicy  (vendor/bin/rule-doc phpqaci.branchNamePolicy)\n";

    private const string REFUSAL = "fatal: detected dubious ownership in repository\n";

    private ContextFactory $factory;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
        $this->factory->project->mkdir('.git');
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function theDecisionPrefersExemptionThenPrefixThenFails(): void
    {
        $decision = new BranchNamePolicyDecision();

        self::assertSame('exempt', $decision->decide(self::DEFAULT_BRANCH, [self::DEFAULT_BRANCH], self::FEATURE)->reason);
        self::assertSame(self::FEATURE, $decision->decide('feature/x', [self::DEFAULT_BRANCH], self::FEATURE, 'bugfix/')->reason);
        $failed = $decision->decide('plan/00001-x', [self::DEFAULT_BRANCH], ...BranchNamePolicyDecision::DEFAULT_PREFIXES);
        self::assertFalse($failed->passes);
        self::assertTrue($failed->isPlanBranch);
        self::assertFalse($decision->decide('wip', [])->isPlanBranch);
    }

    #[Test]
    public function theConfigReadsBothListsAndTreatsAMissingFileAsEmpty(): void
    {
        self::assertNull(new BranchNamePolicyConfig()->load($this->factory->project->path . '/qaConfig')->file);

        $this->factory->project->write('qaConfig/branchNamePolicy.yaml', "# comment\nextra_allowed_prefixes:\n  - release/\nextra_exempt_branches:\n  - php8.4\n  - \"php8.5\"\nother: ignored\n");
        $config = new BranchNamePolicyConfig()->load($this->factory->project->path . '/qaConfig');

        self::assertSame(['release/'], $config->extraAllowedPrefixes);
        self::assertSame(['php8.4', 'php8.5'], $config->extraExemptBranches);
        self::assertStringEndsWith('branchNamePolicy.yaml', (string)$config->file);
    }

    #[Test]
    public function anAllowedBranchPassesWithTheDefaultBranchOriginNames(): void
    {
        $this->factory->processes
            ->willSucceed("feature/thing\n")
            ->willSucceed(self::ORIGIN_MAIN)
        ;

        $result = $this->tool()->run($this->factory->context());

        self::assertTrue($result->isSuccess());
        self::assertSame(
            $this->header('feature/thing')
            . "[branchNamePolicy] PASS — branch 'feature/thing' matches allowed prefix 'feature/'.\n",
            $this->factory->output->fetch(),
        );
        self::assertSame(['git rev-parse --abbrev-ref HEAD', 'git ls-remote --symref origin HEAD'], $this->factory->processes->commandLines());
    }

    #[Test]
    public function theDefaultBranchFallsBackToTheLocalRefAndIsExempt(): void
    {
        $this->factory->processes
            ->willSucceed("main\n")
            ->willFail(128, 'fatal: could not read Username')
            ->willSucceed("refs/remotes/origin/main\n")
        ;

        $result = $this->tool()->run($this->factory->context());

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString("PASS — branch 'main' is exempt", $this->factory->output->fetch());
    }

    /** A private repository checked out by CI: no origin/HEAD, and no credentials to ask the remote. */
    #[Test]
    public function theDefaultBranchTheGitHubEventNamesIsExemptWhereTheRemoteCannotBeAsked(): void
    {
        self::assertTrue($this->runOnTrunkWithAnEventAbout('acme/app'));
        self::assertStringContainsString("PASS — branch 'trunk' is exempt", $this->factory->output->fetch());
    }

    /** A workflow may check out another repository, whose default branch the event does not name. */
    #[Test]
    public function anEventAboutAnotherRepositoryExemptsNothing(): void
    {
        self::assertFalse($this->runOnTrunkWithAnEventAbout('acme/other'));
        self::assertStringContainsString('could not detect default branch', $this->factory->output->fetch());
    }

    #[Test]
    public function configuredExemptionsAndPrefixesApply(): void
    {
        $this->factory->project->write('qaConfig/branchNamePolicy.yaml', "extra_allowed_prefixes:\n  - release/\nextra_exempt_branches:\n  - php8.5\n");
        $this->factory->processes->willSucceed("php8.5\n")->willFail(128)->willFail(128);

        self::assertTrue($this->tool()->run($this->factory->context())->isSuccess());
        self::assertSame(
            "[branchNamePolicy] Current branch: php8.5\n"
            . '[branchNamePolicy] WARNING: could not detect default branch via git symbolic-ref, git ls-remote or the GitHub event.'
            . " If this branch should be exempt, add it to qaConfig/branchNamePolicy.yaml under extra_exempt_branches.\n"
            . '[branchNamePolicy] Loading project overrides from ' . $this->factory->project->path . "/qaConfig/branchNamePolicy.yaml\n"
            . "[branchNamePolicy] PASS — branch 'php8.5' is exempt (default/protected).\n",
            $this->factory->output->fetch(),
        );

        $this->factory->processes->willSucceed("release/1.2\n")->willSucceed(self::ORIGIN_MAIN);
        self::assertTrue($this->tool()->run($this->factory->context())->isSuccess());
    }

    #[Test]
    public function aDisallowedBranchFailsWithGuidanceAndTheIdentifier(): void
    {
        $this->factory->processes->willSucceed("wip-stuff\n")->willSucceed(self::ORIGIN_MAIN);

        $result = $this->tool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(
            $this->header('wip-stuff') . \sprintf(self::GUIDANCE, 'wip-stuff') . self::IDENTIFIER_LINE,
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function aPlanBranchGetsTheExtraLoudGuidance(): void
    {
        $this->factory->processes->willSucceed("plan/00003-x\n")->willSucceed(self::ORIGIN_MAIN);

        $result = $this->tool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame(
            $this->header('plan/00003-x') . \sprintf(self::GUIDANCE, 'plan/00003-x') . self::PLAN_GUIDANCE . self::IDENTIFIER_LINE,
            $this->factory->output->fetch(),
        );
    }

    #[Test]
    public function outsideAWorkTreeAndOnADetachedHeadTheLaneSkips(): void
    {
        $factory = ContextFactory::create();
        $factory->processes->willFail(128, 'not a git repository')->willFail(128, 'not a git repository');
        self::assertSame(ToolOutcomeEnum::Skipped, $this->tool()->run($factory->context())->outcome);
        self::assertStringContainsString('No git repository detected', $factory->output->fetch());
        $factory->project->remove();

        $this->factory->processes->willSucceed("HEAD\n")->willSucceed("true\n");
        self::assertSame(ToolOutcomeEnum::Skipped, $this->tool()->run($this->factory->context())->outcome);
        self::assertStringContainsString('Detached HEAD', $this->factory->output->fetch());
    }

    /** A repository git will not read is not a detached HEAD, and its branch is unjudged. */
    #[Test]
    public function aRepositoryGitRefusesToReadFailsWithItsAnswer(): void
    {
        $this->factory->project->write('.git/HEAD', "ref: refs/heads/main\n");
        $this->factory->processes->willFail(128, self::REFUSAL)->willFail(128, self::REFUSAL);

        $result = $this->tool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('git could not read the repository', $result->summary);
        self::assertStringStartsWith(
            'git cannot read the repository at ' . $this->factory->project->path . ", so no branch name was judged:\n"
            . self::REFUSAL,
            $this->factory->output->fetch(),
        );
    }

    private function runOnTrunkWithAnEventAbout(string $repository): bool
    {
        $event = $this->factory->project->write('event.json', \sprintf('{"repository": {"default_branch": "trunk", "full_name": "%s"}}', $repository));
        $this->factory->processes
            ->willSucceed("trunk\n")
            ->willFail(128, 'fatal: ref refs/remotes/origin/HEAD is not a symbolic ref')
            ->willFail(128, 'fatal: could not read Username')
            ->willSucceed("https://github.com/acme/app\n")
        ;

        return new BranchNamePolicyTool(event: new GitHubEvent(['GITHUB_EVENT_PATH' => $event]))->run($this->factory->context())->isSuccess();
    }

    /** The lane as it runs outside a GitHub workflow, whatever is running these tests. */
    private function tool(): BranchNamePolicyTool
    {
        return new BranchNamePolicyTool(event: new GitHubEvent([]));
    }

    /**
     * What every run on a branch prints before its verdict, with `main` detected as the default branch.
     */
    private function header(string $branch): string
    {
        return '[branchNamePolicy] Current branch: ' . $branch . "\n[branchNamePolicy] Default branch detected: main (answered by origin)\n";
    }
}
