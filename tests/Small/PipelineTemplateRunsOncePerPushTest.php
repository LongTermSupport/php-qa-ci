<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Pipeline\Lane\BranchNamePolicy\BranchNamePolicyDecision;
use LTS\PHPQA\Tests\Support\WorkflowFiles;
use LTS\PHPQA\Tests\Support\WorkflowNode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Defence for the class "a pull request push that starts the pipeline more than once, or starts it
 * with more access than it needs".
 *
 * A push to a branch with an open pull request raises two events, `push` and `pull_request`. A
 * template that listens to both for the same branch runs the whole pipeline twice for every push
 * and reports a second, unrequired result. The shipped pipeline template therefore listens to
 * `pull_request` for every pull request and to `push` only for the default branch, where the run
 * gates a release; a superseded pull request run is cancelled, a default-branch run never is.
 *
 * The same file is the consumers' required check, so its QA job is named by a constant (a name
 * that follows the PHP version leaves branch protection waiting for a check that never arrives),
 * and its token reads and nothing more: the pipeline runs third-party code with that token.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class PipelineTemplateRunsOncePerPushTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../templates/github-actions/php-qa-ci.yml';

    private const string REPOSITORY = __DIR__ . '/../..';

    private const string QA_JOB_NAME = 'QA Pipeline';

    private const string QA_JOB = 'qa';

    private const string SCOPE_JOB = 'scope';

    private const string SHARD_JOB = 'mutation';

    private const string STRATEGY = 'strategy';

    private const string NAME = 'name';

    private const string COVERAGE_JOB = 'coverage-report';

    private const string WRITE = 'write';

    private const string JOBS = 'jobs';

    private const string STEPS = 'steps';

    private const string PUSH = 'push';

    private const string PULL_REQUEST = 'pull_request';

    #[Test]
    public function thePipelineTemplateRunsForEveryPullRequestAndForAPushToTheDefaultBranchOnly(): void
    {
        $triggers = $this->template()->child('on');

        self::assertSame([self::PUSH, self::PULL_REQUEST, 'workflow_dispatch'], $triggers->keys());
        self::assertSame(['types'], $triggers->child(self::PULL_REQUEST)->keys(), 'A pull_request branch filter would leave a pull request to another base without a run.');

        $branches = $triggers->child(self::PUSH, 'branches')->strings();
        self::assertNotSame([], $branches, 'push must name the branches it runs for; a bare push runs for every branch a pull request is raised from.');
        self::assertSame([], $this->workBranchPatterns(...$branches), 'A push to a work branch runs the pipeline a second time beside its pull request.');
        self::assertFalse($triggers->child(self::PUSH)->has('tags'));
    }

    /** The default branch is where a push gates a release, so this repository's own line is listed. */
    #[Test]
    public function thePushTriggerListsThisRepositorysDefaultBranch(): void
    {
        self::assertContains($this->defaultBranchOfThisRepository(), $this->template()->child('on', self::PUSH, 'branches')->strings());
    }

    #[Test]
    public function aSupersededPullRequestRunIsCancelledButADefaultBranchRunNever(): void
    {
        $concurrency = $this->template()->child('concurrency');
        $group       = $concurrency->child('group')->string();

        self::assertNotNull($group, 'The workflow needs a concurrency group.');
        self::assertStringContainsString('github.workflow', $group, 'A group is shared by every workflow of the repository unless it names its own.');
        self::assertStringContainsString('github.event.pull_request.number', $group, 'Pushes to one pull request must share a group, or none is superseded.');
        self::assertStringContainsString('github.run_id', $group, 'Any other run needs a group of its own, or a newer push cancels a default-branch run that gates a release.');
        self::assertSame("\${{ github.event_name == 'pull_request' }}", $concurrency->child('cancel-in-progress')->string());
    }

    #[Test]
    public function theTokenReadsTheRepositoryAndOnlyTheOptInCommentJobWritesAnything(): void
    {
        self::assertSame(['contents' => 'read'], $this->template()->child('permissions')->stringMap());

        $writers = [];
        foreach ($this->template()->child(self::JOBS)->entries() as $id => $job) {
            $granted = $job->child('permissions')->stringMap();
            if (\in_array(self::WRITE, $granted, true)) {
                $writers[$id] = $granted;
            }
        }

        self::assertSame([self::COVERAGE_JOB => ['contents' => 'read', 'pull-requests' => self::WRITE]], $writers);
    }

    #[Test]
    public function theQaJobIsNamedByAConstantAndDetectsThePhpVersionInAStep(): void
    {
        $jobs = $this->template()->child(self::JOBS);
        $qa   = $jobs->child(self::QA_JOB);

        self::assertSame([self::SCOPE_JOB, self::SHARD_JOB, self::QA_JOB, self::COVERAGE_JOB], $jobs->keys(), 'The scope gate runs first, then any Infection shards, then the QA job: a job of its own for the PHP version costs a runner and a check name.');
        self::assertSame([self::SCOPE_JOB, self::SHARD_JOB], $qa->child('needs')->strings());
        self::assertFalse($qa->has('outputs'));

        // Each leg's check name is a constant of its matrix entry: one that followed the PHP
        // version would leave branch protection waiting for a check that never arrives.
        self::assertSame('${{ matrix.check }}', $qa->child(self::NAME)->string());
        self::assertSame('${{ matrix.runner }}', $qa->child('runs-on')->string());
        $legs = [];
        foreach ($qa->child(self::STRATEGY, 'matrix', 'include')->items() as $leg) {
            $legs[$leg->child('runner')->text()] = $leg->child('check')->string();
        }

        self::assertSame(['ubuntu-24.04' => self::QA_JOB_NAME, 'ubuntu-24.04-arm' => self::QA_JOB_NAME . ' on arm64'], $legs, 'The pipeline runs on x86_64 and arm64 by default, each leg under a constant check name.');
        self::assertFalse($qa->child(self::STRATEGY, 'fail-fast')->boolean(), 'A failing leg must not cancel the other, or an arm64-only failure hides an x86_64 result.');

        $setupPhp = array_values(array_filter(
            $qa->child(self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => str_starts_with($step->child('uses')->text(), 'shivammathur/setup-php@'),
        ));
        self::assertCount(1, $setupPhp);
        self::assertMatchesRegularExpression('/^\$\{\{ steps\.[a-z-]+\.outputs\.version \}\}$/', $setupPhp[0]->child('with', 'php-version')->text(), 'The PHP version comes from an earlier step of the same job.');

        $detecting = array_filter($qa->child(self::STEPS)->items(), static fn (WorkflowNode $step): bool => str_contains($step->child('run')->text(), 'composer.json'));
        self::assertNotSame([], $detecting, 'A step must read composer.json for the PHP version.');
    }

    /** A split run must not pass on less than the whole run, and unsplit nothing changes. */
    #[Test]
    public function aSplitInfectionRunIsRequiredAndScoredByEveryLegOfTheQaJob(): void
    {
        $jobs   = $this->template()->child(self::JOBS);
        $shards = $jobs->child(self::SHARD_JOB);

        self::assertStringContainsString("needs.scope.outputs.shards != ''", $shards->child('if')->text(), 'Without the repository variable there is no shard job.');
        self::assertFalse($shards->child(self::STRATEGY, 'fail-fast')->boolean());
        $timeout = $shards->child('timeout-minutes')->integer();
        self::assertNotNull($timeout);
        self::assertLessThanOrEqual(60, $timeout);

        $uploads = array_values(array_filter(
            $shards->child(self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => 'Upload the shard report' === $step->child(self::NAME)->string(),
        ));
        self::assertCount(1, $uploads);
        self::assertSame('error', $uploads[0]->child('with', 'if-no-files-found')->string(), 'A shard that left no report must not stay green.');

        $steps = [];
        foreach ($jobs->child(self::QA_JOB, self::STEPS)->items() as $step) {
            $steps[$step->child(self::NAME)->text()] = $step;
        }

        foreach (['Require every Infection shard to have succeeded', 'Score the Infection shards as one run'] as $name) {
            self::assertArrayHasKey($name, $steps);
            self::assertStringContainsString('!cancelled()', $steps[$name]->child('if')->text(), $name . ' must run even when the pipeline failed.');
            self::assertStringContainsString("needs.scope.outputs.shards != ''", $steps[$name]->child('if')->text());
        }
    }

    /** A hung lane (an Infection run was seen to sit for 20 minutes without output) must not hold the check open for hours. */
    #[Test]
    public function theQaJobIsBoundedInTime(): void
    {
        $timeout = $this->template()->child(self::JOBS, self::QA_JOB, 'timeout-minutes')->integer();

        self::assertNotNull($timeout);
        self::assertLessThanOrEqual(60, $timeout);
    }

    #[Test]
    public function theCoverageReportIsOptInAndNothingWaitsForIt(): void
    {
        $job       = $this->template()->child(self::JOBS, self::COVERAGE_JOB);
        $condition = $job->child('if')->text();

        self::assertStringContainsString('vars.', $condition, 'The report runs only when the project switches it on with a repository variable.');
        // Only a pull request has a head repository, so this also keeps the job off every other event.
        self::assertStringContainsString('github.event.pull_request.head.repo.full_name == github.repository', $condition, 'A pull request from a fork never has a token that can comment.');
        self::assertStringContainsString("needs.scope.outputs.scope != 'docs'", $condition, 'A documentation-only change measures no coverage.');
        self::assertTrue($job->child('continue-on-error')->boolean(), 'A comment that cannot be posted must not fail the pull request.');
        self::assertSame([self::SCOPE_JOB, self::QA_JOB], $job->child('needs')->strings());
        // The shard job is an ancestor that is skipped when Infection is not split, and without a
        // status function GitHub skips every job below a skipped one.
        foreach (['!cancelled()', "needs.scope.result == 'success'", "needs.qa.result == 'success'"] as $part) {
            self::assertStringContainsString($part, $condition);
        }
    }

    #[Test]
    public function theDispatchedToolIsAnOptionOfTheChoiceNotAnEmptyOne(): void
    {
        $inputs = $this->template()->child('on', 'workflow_dispatch', 'inputs')->entries();
        self::assertNotSame([], $inputs);

        foreach ($inputs as $name => $input) {
            if ('choice' !== $input->child('type')->string()) {
                continue;
            }

            $options = $input->child('options')->strings();
            self::assertNotSame([], $options);
            self::assertNotContains('', $options, $name . ' offers an empty option, which GitHub rejects.');
            self::assertContains($input->child('default')->string(), $options, $name . ' must default to one of its options.');
        }
    }

    #[Test]
    public function theQaStepIsReadOnlyAndTheTemplateCommitsNothing(): void
    {
        $steps = array_values(array_filter(
            $this->template()->child(self::JOBS, self::QA_JOB, self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => 'Run QA Pipeline' === $step->child(self::NAME)->string(),
        ));
        self::assertCount(1, $steps);
        self::assertSame('1', $steps[0]->child('env', 'QA_READONLY')->string(), 'A read-only token cannot push, and a pushed fix would carry no check of its own.');

        $template = \Safe\file_get_contents(self::TEMPLATE);
        self::assertStringNotContainsString('AUTO_COMMIT_FIXES', $template);
        self::assertSame(0, \Safe\preg_match('/^\s*(?:git push|git commit)\b/m', $template), 'Fixes are committed by the qa-autofix template, whose same-run gate validates them.');
    }

    /**
     * A push run on the default branch has no pull request to mutation-test, and a full Infection run
     * outlasts the job's time limit there, so no release is ever prepared. Infection stays on for every
     * pull request run, where it covers the diff.
     */
    #[Test]
    public function infectionIsSkippedOnPushAndRunsOnEveryOtherEvent(): void
    {
        foreach ([self::TEMPLATE, self::REPOSITORY . '/.github/workflows/qa.yml'] as $file) {
            $steps = array_values(array_filter(
                WorkflowNode::ofFile($file)->child(self::JOBS, self::QA_JOB, self::STEPS)->items(),
                static fn (WorkflowNode $step): bool => 'Run QA Pipeline' === $step->child(self::NAME)->string(),
            ));
            self::assertCount(1, $steps, $file);
            self::assertSame(
                "\${{ (github.event_name == 'push' || needs.scope.outputs.shards != '') && '0' || '1' }}",
                $steps[0]->child('env', 'useInfection')->string(),
                basename($file) . ' must skip Infection on push and keep it for pull requests.',
            );
        }
    }

    /**
     * An expression in a shell script (`run:`) or in the JavaScript of a github-script step
     * (`script:`) is substituted before the interpreter parses it, so a branch name, an input or a
     * title written by someone else becomes shell or JavaScript syntax. A value reaches a script
     * through `env:` and is read as a variable.
     */
    #[Test]
    public function noScriptOfAWorkflowOrTemplateHoldsAnExpression(): void
    {
        $found = [];
        foreach ($this->workflowFiles() as $file) {
            foreach ($this->expressionsInScriptsOf(WorkflowNode::ofFile($file)) as $expression) {
                $found[] = basename($file) . ': ' . $expression;
            }
        }

        self::assertSame([], $found, 'Pass the value to the script through env: and read it as a shell variable.');
    }

    #[Test]
    public function theGuardFindsAnExpressionInAScript(): void
    {
        $workflow = WorkflowNode::ofYaml(<<<'YAML'
            jobs:
              build:
                steps:
                  - run: echo "${{ github.head_ref }}"
                  - run: echo "$HEAD"
                    env:
                      HEAD: ${{ github.head_ref }}
            YAML);

        self::assertSame(['${{ github.head_ref }}'], $this->expressionsInScriptsOf($workflow));
    }

    #[Test]
    public function theGuardFindsAnExpressionInAGithubScriptInput(): void
    {
        $workflow = WorkflowNode::ofYaml(<<<'YAML'
            jobs:
              comment:
                steps:
                  - uses: actions/github-script@3a2844b7e9c422d3c10d287c895573f7108da1b3 # v9
                    with:
                      script: |
                        const title = '${{ github.event.pull_request.title }}';
                        const run = `${context.runId}`;
                  - uses: actions/github-script@3a2844b7e9c422d3c10d287c895573f7108da1b3 # v9
                    env:
                      TITLE: ${{ github.event.pull_request.title }}
                    with:
                      script: |
                        const title = process.env.TITLE;
            YAML);

        self::assertSame(['${{ github.event.pull_request.title }}'], $this->expressionsInScriptsOf($workflow));
    }

    /**
     * @return list<string> the branch patterns that name a work-branch prefix the branch policy allows
     */
    private function workBranchPatterns(string ...$branches): array
    {
        $prefixes = array_map(static fn (string $prefix): string => rtrim($prefix, '/'), BranchNamePolicyDecision::DEFAULT_PREFIXES);

        return array_values(array_filter(
            $branches,
            static fn (string $branch): bool => '**' === $branch || \in_array(rtrim($branch, '/*'), $prefixes, true),
        ));
    }

    /** @return list<string> every expression that sits inside a script of the workflow: those of every `run:` first, then those of every `script:` */
    private function expressionsInScriptsOf(WorkflowNode $workflow): array
    {
        $found = [];
        foreach (['run', 'script'] as $key) {
            foreach ($workflow->stringsUnderKey($key) as $script) {
                $found = [...$found, ...$this->expressionsIn($script)];
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function expressionsIn(string $script): array
    {
        $matches = [];
        \Safe\preg_match_all('/\$\{\{.*?\}\}/s', $script, $matches);

        $captures = $matches[0] ?? [];

        return \is_array($captures) ? array_values(array_filter($captures, is_string(...))) : [];
    }

    private function defaultBranchOfThisRepository(): string
    {
        $composer = WorkflowNode::ofJson(\Safe\file_get_contents(self::REPOSITORY . '/composer.json'));
        $version  = [];
        self::assertSame(1, \Safe\preg_match('/(\d+\.\d+)/', $composer->child('require', 'php')->text(), $version), 'composer.json states no PHP version.');
        $majorMinor = $version[1] ?? null;
        self::assertNotNull($majorMinor);

        return 'php' . $majorMinor;
    }

    private function template(): WorkflowNode
    {
        return WorkflowNode::ofFile(self::TEMPLATE);
    }

    /** @return list<string> */
    private function workflowFiles(): array
    {
        $files = [
            ...WorkflowFiles::in(self::REPOSITORY . '/.github/workflows'),
            ...WorkflowFiles::actionsIn(self::REPOSITORY . '/.github/actions'),
            ...WorkflowFiles::in(self::REPOSITORY . '/templates/github-actions'),
            ...WorkflowFiles::actionsIn(self::REPOSITORY . '/templates/github-actions'),
        ];
        sort($files);

        return $files;
    }
}
