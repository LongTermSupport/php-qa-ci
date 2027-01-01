<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane;

use LTS\PHPQA\PHPStan\Rules\RuleIdentifierInterface;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\BranchNamePolicyConfig;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\BranchNamePolicyDecision;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitBranches;
use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\GitHubEvent;
use LTS\PHPQA\Pipeline\Lane\Git\GitRepository;
use LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto;
use LTS\PHPQA\Pipeline\Tool\ToolContext;
use LTS\PHPQA\Pipeline\Tool\ToolInterface;

/**
 * A PR branch must use an allowed prefix (feature/, bugfix/, chore/,
 * hotfix/, plus any the project adds), never plan/*. The detected default
 * branch and any configured exemptions pass. Outside a git work tree, or on
 * a detached HEAD, there is nothing to judge.
 *
 * @internal
 */
final readonly class BranchNamePolicyTool implements ToolInterface
{
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.branchNamePolicy';

    private const string RULE      = '==============================================================================';

    public function __construct(
        private BranchNamePolicyDecision $decision = new BranchNamePolicyDecision(),
        private BranchNamePolicyConfig $config = new BranchNamePolicyConfig(),
        private GitHubEvent $event = new GitHubEvent(),
    ) {
    }

    public function name(): string
    {
        return 'branchNamePolicy';
    }

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    public function run(ToolContext $context): ToolResultDto
    {
        $root = $context->config->paths->projectRoot;
        $git  = new GitBranches($context->processes, $root);

        if (!$git->isWorkTree()) {
            $refused = $this->refused($context, $git);
            if ($refused instanceof ToolResultDto) {
                return $refused;
            }

            $context->writeln(\sprintf('[branchNamePolicy] No git repository detected at %s — skipping check.', $root));

            return ToolResultDto::skipped('not a git work tree');
        }

        $branch = $git->currentBranch();
        if (null === $branch) {
            // git answers HEAD on a detached checkout; no answer may be a repository it will not read.
            $refused = $this->refused($context, $git);
            if ($refused instanceof ToolResultDto) {
                return $refused;
            }

            $context->writeln('[branchNamePolicy] Detached HEAD or no branch detected — skipping check.');

            return ToolResultDto::skipped('detached HEAD');
        }

        $context->writeln('[branchNamePolicy] Current branch: ' . $branch);

        $exempt        = [];
        $answer        = $git->defaultBranchAnswer();
        $defaultBranch = $answer->name ?? $this->declaredDefaultBranch($git);
        if (null !== $defaultBranch) {
            $context->writeln('[branchNamePolicy] Default branch detected: ' . $defaultBranch . ' (answered by ' . ($answer->answeredBy ?? 'the GitHub event') . ')');
            $exempt[] = $defaultBranch;
        } else {
            $context->writeln('[branchNamePolicy] WARNING: could not detect default branch via git symbolic-ref, git ls-remote or the GitHub event. If this branch should be exempt, add it to qaConfig/branchNamePolicy.yaml under extra_exempt_branches.');
        }

        $overrides = $this->config->load($context->config->paths->projectConfigDir);
        if (null !== $overrides->file) {
            $context->writeln('[branchNamePolicy] Loading project overrides from ' . $overrides->file);
        }

        $prefixes = [...BranchNamePolicyDecision::DEFAULT_PREFIXES, ...$overrides->extraAllowedPrefixes];
        $exempt   = [...$exempt, ...$overrides->extraExemptBranches];

        $verdict = $this->decision->decide($branch, $exempt, ...$prefixes);
        if ($verdict->passes) {
            $context->writeln('exempt' === $verdict->reason
                ? \sprintf("[branchNamePolicy] PASS — branch '%s' is exempt (default/protected).", $branch)
                : \sprintf("[branchNamePolicy] PASS — branch '%s' matches allowed prefix '%s'.", $branch, (string)$verdict->reason));

            return ToolResultDto::passed();
        }

        $this->failureGuidance($context, $branch, $verdict->isPlanBranch, ...$prefixes);
        $context->writeIdentifier(self::IDENTIFIER);

        return ToolResultDto::failed(\sprintf("branch '%s' matches no allowed prefix", $branch));
    }

    /**
     * The default branch the GitHub event names, where origin is the repository
     * the event describes: a workflow may check out another one.
     */
    private function declaredDefaultBranch(GitBranches $git): ?string
    {
        $declared = $this->event->defaultBranch();
        if (null === $declared) {
            return null;
        }

        $origin = $git->originUrl();

        return null !== $origin && $this->event->describes($origin) ? $declared : null;
    }

    /** The failure for a repository git will not read, or null when it reads it or there is none. */
    private function refused(ToolContext $context, GitBranches $git): ?ToolResultDto
    {
        $probe = $git->workTreeProbe();
        if ($probe->succeeded()) {
            return null;
        }

        return new GitRepository()->refusal($context, self::IDENTIFIER, 'no branch name was judged', $probe->output, 'git could not read the repository');
    }

    private function failureGuidance(ToolContext $context, string $branch, bool $isPlanBranch, string ...$prefixes): void
    {
        $context->writeln('');
        $context->writeln(self::RULE);
        $context->writeln('branchNamePolicy: DISALLOWED BRANCH');
        $context->writeln(self::RULE);
        $context->writeln('');
        $context->writeln('Current branch: ' . $branch);
        $context->writeln('');
        $context->writeln('Allowed prefixes:');
        foreach ($prefixes as $prefix) {
            $context->writeln('    - ' . $prefix);
        }

        $context->writeln('');
        $context->writeln('Rule:');
        $context->writeln('    A PR represents a new feature or a bug fix, never a single plan.');
        $context->writeln('    Plans land as commits on feature/bugfix branches.');
        $context->writeln('');
        $context->writeln('Full convention: vendor/lts/php-qa-ci/CLAUDE/branch-policy.md');
        $context->writeln('');
        $context->writeln('To extend the allow-list for this project (additive only), create qaConfig/branchNamePolicy.yaml with:');
        $context->writeln('    extra_allowed_prefixes:');
        $context->writeln('      - release/');
        $context->writeln('    extra_exempt_branches:');
        $context->writeln('      - integration');
        $context->writeln('');

        if (!$isPlanBranch) {
            return;
        }

        $context->writeln(self::RULE);
        $context->writeln('‼  PLAN BRANCH DETECTED — STOP AND READ');
        $context->writeln(self::RULE);
        $context->writeln('');
        $context->writeln('You are on a plan/* branch. Plans are atomic pieces of work and MUST NOT be the unit of a PR.');
        $context->writeln('A feature/bugfix branch may carry zero or more plans, each landing as one (or more) commit(s).');
        $context->writeln('');
        $context->writeln('What to do:');
        $context->writeln('  1. git checkout -b feature/your-feature-name   # or bugfix/, chore/, hotfix/');
        $context->writeln('  2. Bring your plan commits onto the feature branch (cherry-pick or merge).');
        $context->writeln('  3. Open the PR from the feature branch — never from plan/*.');
        $context->writeln('');
    }
}
