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
use Symfony\Component\Yaml\Yaml;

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

    // The x86_64 runner: the repository variable's label, for a private repository's run that is not a fork pull request only.
    private const string X86_RUNNER = "\${{ (github.event_name != 'pull_request' || github.event.pull_request.head.repo.full_name == github.repository) && github.event.repository.private && vars.CI_RUNNER_LABEL || 'ubuntu-24.04' }}";

    private const string QA_JOB_NAME = 'QA Pipeline';

    private const string QA_JOB = 'qa';

    private const string SCOPE_JOB = 'scope';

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

        self::assertSame([self::SCOPE_JOB, self::QA_JOB, 'qa-arm64', self::COVERAGE_JOB], $jobs->keys(), 'The scope gate runs first, then one QA job per architecture: a job of its own for the PHP version costs a runner and a check name.');
        self::assertSame(self::SCOPE_JOB, $qa->child('needs')->string());
        self::assertFalse($qa->has('outputs'));

        // Each leg's check name is a constant of its job: one that followed the PHP
        // version would leave branch protection waiting for a check that never arrives.
        self::assertSame(self::QA_JOB_NAME, $qa->child(self::NAME)->string());
        self::assertSame(self::X86_RUNNER, $qa->child('runs-on')->string(), 'The x86_64 runner is ubuntu-24.04 unless CI_RUNNER_LABEL names another.');
        self::assertFalse($qa->has('strategy'));
        self::assertSame('${{ !cancelled() }}', $qa->child('if')->string(), 'The x86_64 leg always reports.');

        $setupPhp = array_values(array_filter(
            $qa->child(self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => str_starts_with($step->child('uses')->text(), 'shivammathur/setup-php@'),
        ));
        self::assertCount(1, $setupPhp);
        self::assertMatchesRegularExpression('/^\$\{\{ steps\.[a-z-]+\.outputs\.version \}\}$/', $setupPhp[0]->child('with', 'php-version')->text(), 'The PHP version comes from an earlier step of the same job.');

        $detecting = array_filter($qa->child(self::STEPS)->items(), static fn (WorkflowNode $step): bool => str_contains($step->child('run')->text(), 'composer.json'));
        self::assertNotSame([], $detecting, 'A step must read composer.json for the PHP version.');
    }

    /**
     * The arm64 leg is switched off by the repository variable CI_ARM_LEG being 'off', never by
     * deleting its job: it keeps its check name and runner, runs by default, and has the steps
     * of the x86_64 job.
     */
    #[Test]
    public function theArm64LegIsItsOwnJobSwitchedOffByTheVariableAndByNothingElse(): void
    {
        $jobs = $this->template()->child(self::JOBS);
        $arm  = $jobs->child('qa-arm64');

        self::assertSame(self::QA_JOB_NAME . ' on arm64', $arm->child(self::NAME)->string());
        self::assertSame('ubuntu-24.04-arm', $arm->child('runs-on')->string());
        self::assertSame('${{ !cancelled() && vars.CI_ARM_LEG != \'off\' }}', $arm->child('if')->string());
        self::assertSame(self::SCOPE_JOB, $arm->child('needs')->string());

        $autofix = WorkflowNode::ofFile(self::REPOSITORY . '/templates/github-actions/qa-autofix.yml')->child(self::JOBS);
        self::assertSame('QA gate (read-only qa)', $autofix->child('gate')->child(self::NAME)->string());
        self::assertSame('QA gate (read-only qa) on arm64', $autofix->child('gate-arm64')->child(self::NAME)->string());
        self::assertSame('ubuntu-24.04-arm', $autofix->child('gate-arm64')->child('runs-on')->string());
        self::assertSame(self::X86_RUNNER, $autofix->child('gate')->child('runs-on')->string());
        $normalise = static fn (string $condition): string => trim(\Safe\preg_replace('/\s+/', ' ', $condition));
        self::assertSame(
            str_replace(' }}', " && vars.CI_ARM_LEG != 'off' }}", $normalise($autofix->child('gate')->child('if')->text())),
            $normalise($autofix->child('gate-arm64')->child('if')->text()),
            "gate-arm64 runs under gate's condition and the CI_ARM_LEG clause, and under nothing else.",
        );
        self::assertStringNotContainsString('CI_ARM_LEG', $autofix->child('gate')->child('if')->text());
        self::assertSame(['gate', 'gate-arm64'], $autofix->child('gate-status')->child('needs')->strings(), 'gate-status reads both legs.');
    }

    /** The two legs of each template cannot drift apart: every step, whole, is the same but for the architecture named in an artifact. */
    #[Test]
    public function bothLegsOfATemplateRunTheSameStepsWhole(): void
    {
        $pipeline = $this->steps(self::TEMPLATE, 'qa');
        $arm      = $this->steps(self::TEMPLATE, 'qa-arm64');
        self::assertNotSame([], $pipeline);
        self::assertSame($pipeline, str_replace('arm64', 'amd64', $arm), 'qa and qa-arm64 differ in a step.');

        $gate = $this->steps(self::REPOSITORY . '/templates/github-actions/qa-autofix.yml', 'gate');
        self::assertNotSame([], $gate);
        self::assertSame($gate, $this->steps(self::REPOSITORY . '/templates/github-actions/qa-autofix.yml', 'gate-arm64'), 'gate and gate-arm64 differ in a step.');
    }

    /**
     * A repository variable names the x86_64 runner, so a pull request from a fork must never
     * reach it: on a self-hosted label it would run the fork's code on the owner's machine.
     */
    #[Test]
    public function theRunnerLabelVariableIsReadOnlyForARunThatIsNotAForkPullRequest(): void
    {
        $files = [
            self::TEMPLATE                                                      => 'qa',
            self::REPOSITORY . '/templates/github-actions/qa-autofix.yml'       => 'gate',
            self::REPOSITORY . '/.github/workflows/qa.yml'                      => 'qa',
        ];
        foreach ($files as $file => $job) {
            self::assertSame(self::X86_RUNNER, WorkflowNode::ofFile($file)->child(self::JOBS, $job, 'runs-on')->string(), basename($file) . ' reads CI_RUNNER_LABEL for a fork pull request.');
        }
    }

    /**
     * The step that unpacks the deploy keys writes private keys into ~/.ssh, and a runner that is
     * not thrown away after one job would hand them to the next job of any repository. Every job
     * that runs it ends with a step that removes them, whatever the job's outcome.
     */
    #[Test]
    public function everyJobThatWritesDeployKeysEndsWithAnAlwaysStepThatRemovesThem(): void
    {
        $file = self::REPOSITORY . '/templates/github-actions/qa-autofix.yml';
        foreach (['autofix', 'gate', 'gate-arm64'] as $job) {
            $steps = WorkflowNode::ofFile($file)->child(self::JOBS, $job, self::STEPS)->items();
            $names = array_map(static fn (WorkflowNode $step): string => $step->child(self::NAME)->text(), $steps);
            self::assertCount(1, array_filter($names, static fn (string $name): bool => str_starts_with($name, 'Install SSH deploy keys')), $job . ' unpacks the deploy keys once.');

            $last = array_last($steps);
            self::assertStringStartsWith('Remove the deploy keys', $last->child(self::NAME)->text(), $job . ' does not end with the clean-up step.');
            self::assertSame('${{ always() }}', $last->child('if')->string(), $job . ' removes the keys only when it succeeds.');
            self::assertStringContainsString('rm -f "${HOME}"/.ssh/github_deploy_*', $last->child('run')->text());
            self::assertStringContainsString('.ssh/config', $last->child('run')->text(), 'The step does not strip the config entries.');
            self::assertStringContainsString('^github_deploy_', $last->child('run')->text(), 'The step does not strip the config entries of the deploy hosts.');
        }

        $docs = \Safe\file_get_contents(self::REPOSITORY . '/docs/github-actions.md');
        self::assertStringContainsString('ephemeral', $docs, 'The docs must say the CI_RUNNER_LABEL runner is ephemeral.');
        self::assertStringContainsString('coverage-report', $docs);
    }

    /**
     * A self-hosted runner has its PHP provisioned by root, no sudo for job users and an egress
     * allowlist, so setup-php (which downloads and installs) runs on a GitHub-hosted runner only.
     * There, a step that installs nothing checks that the provisioned PHP is the one the detect
     * step chose and that every extension is loaded, and fails with a message when it is not.
     * Only the jobs whose runner the label variable can choose carry the pair; the legs on a fixed
     * arm64 label carry it too, so both legs of a template keep identical steps.
     */
    #[Test]
    public function setupPhpRunsOnAHostedRunnerAndASelfHostedRunnerChecksItsOwnPhp(): void
    {
        $autofix = self::REPOSITORY . '/templates/github-actions/qa-autofix.yml';
        $jobs    = [
            self::TEMPLATE => ['qa', 'qa-arm64'],
            $autofix       => ['gate', 'gate-arm64'],
        ];
        foreach ($jobs as $file => $ids) {
            foreach ($ids as $id) {
                $job   = WorkflowNode::ofFile($file)->child(self::JOBS, $id);
                $steps = $job->child(self::STEPS)->items();
                $at    = null;
                foreach ($steps as $index => $step) {
                    if (str_starts_with($step->child('uses')->text(), 'shivammathur/setup-php@')) {
                        $at = $index;
                    }
                }

                self::assertNotNull($at, $id . ' has no setup-php step.');
                $setup = $steps[$at];
                $check = $steps[$at + 1] ?? null;
                self::assertNotNull($check, $id . ' has no step after setup-php.');
                $where = basename($file) . ' ' . $id;

                self::assertStringContainsString("runner.environment == 'github-hosted'", $setup->child('if')->text(), $where . ': setup-php must run on a hosted runner only.');
                self::assertStringStartsWith('Check the pre-provisioned PHP', $check->child(self::NAME)->text(), $where);
                self::assertSame(str_replace("== 'github-hosted'", "!= 'github-hosted'", $setup->child('if')->text()), $check->child('if')->text(), $where . ': the check runs exactly where setup-php does not.');

                // One source for the version and the extensions, read by both steps.
                self::assertSame('${{ steps.php.outputs.version }}', $setup->child('with', 'php-version')->text(), $where);
                self::assertSame('${{ steps.php.outputs.version }}', $check->child('env', 'PHP_VERSION')->text(), $where);
                self::assertSame('${{ env.QA_PHP_EXTENSIONS }}', $setup->child('with', 'extensions')->text(), $where);
                self::assertSame('${{ env.QA_PHP_EXTENSIONS }}', $check->child('env', 'EXTENSIONS')->text(), $where);
                self::assertNotSame('', $job->child('env', 'QA_PHP_EXTENSIONS')->text(), $where . ' lists no extensions.');
                foreach (['filter', 'hash', 'openssl', 'pcntl', 'posix', 'tokenizer'] as $own) {
                    self::assertContains($own, explode(' ', $check->child('env', 'EXTRA_EXTENSIONS')->text()), $where . ' does not require ' . $own);
                }

                $run = $check->child('run')->text();
                foreach (['sudo', 'apt', 'curl', 'wget', 'setup-php'] as $forbidden) {
                    self::assertStringNotContainsString($forbidden, $run, $where . ' calls ' . $forbidden . ' on a runner that allows none of it.');
                }

                // A coverage driver is optional: the pipeline runs without one, so no job may require it.
                $required = [...explode(' ', $check->child('env', 'EXTRA_EXTENSIONS')->text()), ...explode(', ', $job->child('env', 'QA_PHP_EXTENSIONS')->text())];
                foreach (['pcov', 'xdebug'] as $driver) {
                    self::assertNotContains($driver, $required, $where . ' requires the coverage driver ' . $driver . ', which the self-hosted runner does not have.');
                }

                // The runner has several PHP versions and a job user cannot switch: the check selects
                // php<major.minor> and puts a `php` link to it first on PATH for the later steps.
                self::assertStringContainsString('command -v "php${PHP_VERSION}"', $run, $where);
                self::assertStringContainsString('"${RUNNER_TEMP}/', $run, $where . ': the PATH directory must be under RUNNER_TEMP.');
                self::assertStringNotContainsString('GITHUB_WORKSPACE', $run, $where);
                self::assertStringContainsString('ln -sfn "${php_binary}" "${shim}/php"', $run, $where);
                // php whose output a command substitution captures sends its warnings to stderr, and a
                // crash of it ends in a message, not a silent exit.
                self::assertStringContainsString('if ! installed="$(php -d display_errors=stderr -r ', $run, $where);
                self::assertStringNotContainsString('="$(php -r', $run, $where);
                self::assertStringContainsString('::error::php crashed', $run, $where);
                self::assertStringContainsString('>> "${GITHUB_PATH}"', $run, $where);
                self::assertStringContainsString('php${PHP_VERSION} is not installed', $run, $where . ': a missing php<version> must fail with a message.');
                self::assertStringContainsString('composer --version failed', $run, $where . ': a composer that cannot report its version must fail with a message.');
                self::assertStringNotContainsString('${{', $run, $where);

                self::assertStringContainsString('extension_loaded', $run, $where);
                self::assertStringContainsString('PHP_MAJOR_VERSION', $run, $where);
                self::assertStringContainsString('Composer version 2.', $run, $where);
                self::assertStringContainsString('exit 1', $run, $where);
            }
        }

        // The autofix job runs on a hosted runner the variable cannot change, so it stays as it was.
        $autofixSetup = array_values(array_filter(
            WorkflowNode::ofFile($autofix)->child(self::JOBS, 'autofix', self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => str_starts_with($step->child('uses')->text(), 'shivammathur/setup-php@'),
        ));
        self::assertCount(1, $autofixSetup);
        self::assertSame('ubuntu-latest', WorkflowNode::ofFile($autofix)->child(self::JOBS, 'autofix', 'runs-on')->string());
        self::assertFalse($autofixSetup[0]->has('if'));

        self::assertSame(
            \Safe\file_get_contents(self::TEMPLATE),
            \Safe\file_get_contents(self::REPOSITORY . '/.github/workflows/qa.yml'),
        );
        $docs = \Safe\file_get_contents(self::REPOSITORY . '/docs/github-actions.md');
        self::assertStringContainsString('pre-provisioned', $docs);
        self::assertStringContainsString('no `sudo`', $docs);
    }

    /** The gate pushes nothing (autofix does), so its checkouts do not keep the token in .git/config, where a self-hosted runner would leave it. */
    #[Test]
    public function theGateCheckoutsKeepNoCredentials(): void
    {
        $file = self::REPOSITORY . '/templates/github-actions/qa-autofix.yml';
        foreach (['gate', 'gate-arm64'] as $job) {
            $checkout = WorkflowNode::ofFile($file)->child(self::JOBS, $job, self::STEPS, 0);
            self::assertStringStartsWith('actions/checkout@', $checkout->child('uses')->text());
            self::assertFalse($checkout->child('with', 'persist-credentials')->boolean(), $job . ' keeps the token after checkout.');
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
        self::assertStringContainsString(self::PULL_REQUEST, $condition);
        self::assertStringContainsString('github.repository', $condition, 'A pull request from a fork never has a token that can comment.');
        self::assertTrue($job->child('continue-on-error')->boolean(), 'A comment that cannot be posted must not fail the pull request.');
        self::assertSame(self::QA_JOB, $job->child('needs')->string());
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
                "\${{ github.event_name == 'push' && '0' || '1' }}",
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

    /** The whole steps of a job, as JSON, so that two jobs compare by every key of every step. */
    private function steps(string $file, string $job): string
    {
        $workflow = Yaml::parseFile($file);
        self::assertIsArray($workflow);
        $jobs = $workflow[self::JOBS] ?? null;
        self::assertIsArray($jobs);
        $definition = $jobs[$job] ?? null;
        self::assertIsArray($definition);

        return \Safe\json_encode($definition[self::STEPS] ?? []);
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
