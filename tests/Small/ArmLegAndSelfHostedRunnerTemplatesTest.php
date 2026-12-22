<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Tests\Support\WorkflowNode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Defence for the class "a switch or a runner choice in a shipped template that changes more than
 * it says".
 *
 * The arm64 leg of each template is a job of its own that the repository variable CI_ARM_LEG
 * switches off, and the x86_64 job's runner label comes from CI_RUNNER_LABEL. Neither may reach a
 * fork's pull request or a public repository, the two legs must keep identical steps, a job that
 * unpacks deploy keys must remove them, and a self-hosted runner, which cannot install anything,
 * checks the PHP it was given instead of setting PHP up.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class ArmLegAndSelfHostedRunnerTemplatesTest extends TestCase
{
    private const string PIPELINE = __DIR__ . '/../../templates/github-actions/php-qa-ci.yml';

    private const string AUTOFIX = __DIR__ . '/../../templates/github-actions/qa-autofix.yml';

    private const string THIS_REPOSITORYS_PIPELINE = __DIR__ . '/../../.github/workflows/qa.yml';

    private const string DOCS = __DIR__ . '/../../docs/github-actions.md';

    // The x86_64 runner: the repository variable's label, for a private repository's run that is not a fork pull request only.
    private const string X86_RUNNER = "\${{ (github.event_name != 'pull_request' || github.event.pull_request.head.repo.full_name == github.repository) && github.event.repository.private && vars.CI_RUNNER_LABEL || 'ubuntu-24.04' }}";

    private const string ARM_RUNNER = 'ubuntu-24.04-arm';

    private const string QA = 'qa';

    private const string QA_ARM = 'qa-arm64';

    private const string GATE = 'gate';

    private const string GATE_ARM = 'gate-arm64';

    private const string AUTOFIX_JOB = 'autofix';

    private const string JOBS = 'jobs';

    private const string STEPS = 'steps';

    private const string NAME = 'name';

    private const string RUNS_ON = 'runs-on';

    private const string CONDITION = 'if';

    private const string USES = 'uses';

    private const string WITH = 'with';

    private const string ENV = 'env';

    private const string RUN = 'run';

    private const string SETUP_PHP = 'shivammathur/setup-php@';

    private const string VERSION = '${{ steps.php.outputs.version }}';

    private const string EXTENSIONS = '${{ env.QA_PHP_EXTENSIONS }}';

    private const string HOSTED = "== 'github-hosted'";

    /**
     * The arm64 leg is switched off by the repository variable CI_ARM_LEG being 'off', never by
     * deleting its job: it keeps its check name and runner and runs by default.
     */
    #[Test]
    public function theArm64LegIsItsOwnJobSwitchedOffByTheVariableAndByNothingElse(): void
    {
        $arm = $this->job(self::PIPELINE, self::QA_ARM);

        self::assertSame('QA Pipeline on arm64', $arm->child(self::NAME)->string());
        self::assertSame(self::ARM_RUNNER, $arm->child(self::RUNS_ON)->string());
        self::assertSame('${{ !cancelled() && vars.CI_ARM_LEG != \'off\' }}', $arm->child(self::CONDITION)->string());
        self::assertSame('scope', $arm->child('needs')->string());

        self::assertSame('QA gate (read-only qa)', $this->job(self::AUTOFIX, self::GATE)->child(self::NAME)->string());
        self::assertSame('QA gate (read-only qa) on arm64', $this->job(self::AUTOFIX, self::GATE_ARM)->child(self::NAME)->string());
        self::assertSame(self::ARM_RUNNER, $this->job(self::AUTOFIX, self::GATE_ARM)->child(self::RUNS_ON)->string());
        self::assertSame(self::X86_RUNNER, $this->job(self::AUTOFIX, self::GATE)->child(self::RUNS_ON)->string());

        $gateCondition = $this->normalised($this->job(self::AUTOFIX, self::GATE)->child(self::CONDITION)->text());
        self::assertSame(
            str_replace(' }}', " && vars.CI_ARM_LEG != 'off' }}", $gateCondition),
            $this->normalised($this->job(self::AUTOFIX, self::GATE_ARM)->child(self::CONDITION)->text()),
            "gate-arm64 runs under gate's condition and the CI_ARM_LEG clause, and under nothing else.",
        );
        self::assertStringNotContainsString('CI_ARM_LEG', $gateCondition);
        self::assertSame([self::GATE, self::GATE_ARM], $this->job(self::AUTOFIX, 'gate-status')->child('needs')->strings(), 'gate-status reads both legs.');
    }

    /** The two legs of each template cannot drift apart: every step, whole, is the same but for the architecture named in an artifact. */
    #[Test]
    public function bothLegsOfATemplateRunTheSameStepsWhole(): void
    {
        $pipeline = $this->steps(self::PIPELINE, self::QA);
        self::assertNotSame('[]', $pipeline);
        self::assertSame($pipeline, str_replace('arm64', 'amd64', $this->steps(self::PIPELINE, self::QA_ARM)), 'qa and qa-arm64 differ in a step.');

        $gate = $this->steps(self::AUTOFIX, self::GATE);
        self::assertNotSame('[]', $gate);
        self::assertSame($gate, $this->steps(self::AUTOFIX, self::GATE_ARM), 'gate and gate-arm64 differ in a step.');
    }

    /**
     * A repository variable names the x86_64 runner, so a pull request from a fork must never
     * reach it: on a self-hosted label it would run the fork's code on the owner's machine.
     */
    #[Test]
    public function theRunnerLabelVariableIsReadOnlyForAPrivateRepositoryAndARunThatIsNotAForkPullRequest(): void
    {
        foreach ([[self::PIPELINE, self::QA], [self::AUTOFIX, self::GATE], [self::THIS_REPOSITORYS_PIPELINE, self::QA]] as [$file, $id]) {
            self::assertSame(self::X86_RUNNER, $this->job($file, $id)->child(self::RUNS_ON)->string(), basename($file) . ' reads CI_RUNNER_LABEL for a fork or a public repository.');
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
        foreach ([self::AUTOFIX_JOB, self::GATE, self::GATE_ARM] as $id) {
            $steps = $this->job(self::AUTOFIX, $id)->child(self::STEPS)->items();
            $names = array_map(static fn (WorkflowNode $step): string => $step->child(self::NAME)->text(), $steps);
            self::assertCount(1, array_filter($names, static fn (string $name): bool => str_starts_with($name, 'Install SSH deploy keys')), $id . ' unpacks the deploy keys once.');

            $last = array_last($steps);
            self::assertNotNull($last, $id . ' has no steps.');
            $script = $last->child(self::RUN)->text();
            self::assertStringStartsWith('Remove the deploy keys', $last->child(self::NAME)->text(), $id . ' does not end with the clean-up step.');
            self::assertSame('${{ always() }}', $last->child(self::CONDITION)->string(), $id . ' removes the keys only when it succeeds.');
            self::assertStringContainsString('rm -f "${HOME}"/.ssh/github_deploy_*', $script);
            self::assertStringContainsString('.ssh/config', $script, 'The step does not strip the config entries.');
            self::assertStringContainsString('^github_deploy_', $script, 'The step does not strip the config entries of the deploy hosts.');
        }

        $docs = \Safe\file_get_contents(self::DOCS);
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
        foreach ([[self::PIPELINE, self::QA], [self::PIPELINE, self::QA_ARM], [self::AUTOFIX, self::GATE], [self::AUTOFIX, self::GATE_ARM]] as [$file, $id]) {
            $job   = $this->job($file, $id);
            $steps = $job->child(self::STEPS)->items();
            $at    = $this->setupPhpIndex(...$steps);
            $setup = $steps[$at];
            $check = $steps[$at + 1] ?? null;
            self::assertNotNull($check, $id . ' has no step after setup-php.');
            $where = basename($file) . ' ' . $id;

            self::assertStringContainsString('runner.environment ' . self::HOSTED, $setup->child(self::CONDITION)->text(), $where . ': setup-php must run on a hosted runner only.');
            self::assertStringStartsWith('Check the pre-provisioned PHP', $check->child(self::NAME)->text(), $where);
            self::assertSame(str_replace(self::HOSTED, "!= 'github-hosted'", $setup->child(self::CONDITION)->text()), $check->child(self::CONDITION)->text(), $where . ': the check runs exactly where setup-php does not.');

            // One source for the version and the extensions, read by both steps.
            self::assertSame(self::VERSION, $setup->child(self::WITH, 'php-version')->text(), $where);
            self::assertSame(self::VERSION, $check->child(self::ENV, 'PHP_VERSION')->text(), $where);
            // setup-php's input holds the list itself (an action input must hold no expression), and the
            // job's variable is the same literal, which the check step reads from its env.
            $listed = $job->child(self::ENV, 'QA_PHP_EXTENSIONS')->text();
            self::assertNotSame('', $listed, $where . ' lists no extensions.');
            self::assertSame($listed, $setup->child(self::WITH, 'extensions')->text(), $where . ': the extensions of setup-php and of the check differ.');
            self::assertStringNotContainsString('${{', $listed, $where);
            self::assertSame(self::EXTENSIONS, $check->child(self::ENV, 'EXTENSIONS')->text(), $where);

            $extra = explode(' ', $check->child(self::ENV, 'EXTRA_EXTENSIONS')->text());
            foreach (['filter', 'hash', 'openssl', 'pcntl', 'posix', 'tokenizer'] as $own) {
                self::assertContains($own, $extra, $where . ' does not require ' . $own);
            }

            // A coverage driver is optional: the pipeline runs without one, so no job may require it.
            $required = [...$extra, ...explode(', ', $job->child(self::ENV, 'QA_PHP_EXTENSIONS')->text())];
            foreach (['pcov', 'xdebug'] as $driver) {
                self::assertNotContains($driver, $required, $where . ' requires the coverage driver ' . $driver . ', which the self-hosted runner does not have.');
            }

            $this->assertCheckScript($check->child(self::RUN)->text(), $where);
        }

        // The autofix job runs on a hosted runner the variable cannot change, so it stays as it was.
        $autofix = $this->job(self::AUTOFIX, self::AUTOFIX_JOB);
        $setups  = array_values(array_filter(
            $autofix->child(self::STEPS)->items(),
            static fn (WorkflowNode $step): bool => str_starts_with($step->child(self::USES)->text(), self::SETUP_PHP),
        ));
        self::assertCount(1, $setups);
        self::assertSame('ubuntu-latest', $autofix->child(self::RUNS_ON)->string());
        self::assertFalse($setups[0]->has(self::CONDITION));

        self::assertSame(\Safe\file_get_contents(self::PIPELINE), \Safe\file_get_contents(self::THIS_REPOSITORYS_PIPELINE));
        $docs = \Safe\file_get_contents(self::DOCS);
        self::assertStringContainsString('pre-provisioned', $docs);
        self::assertStringContainsString('no `sudo`', $docs);
    }

    /**
     * The gate's checkout keeps the token, as it did before the legs became jobs: the changelog
     * check of a default-branch run asks the remote for its default branch, which fails without it.
     * A self-hosted runner is protected by being ephemeral, and by the deploy-key clean-up.
     */
    #[Test]
    public function theGateCheckoutsKeepTheDefaultCredentialHandling(): void
    {
        foreach ([self::GATE, self::GATE_ARM] as $id) {
            $checkout = $this->job(self::AUTOFIX, $id)->child(self::STEPS, 0);
            self::assertStringStartsWith('actions/checkout@', $checkout->child(self::USES)->text());
            self::assertFalse($checkout->child(self::WITH)->has('persist-credentials'), $id . ' overrides persist-credentials.');
        }

        $docs = \Safe\file_get_contents(self::DOCS);
        self::assertStringContainsString('keeps the token', $docs, 'The docs must say why the gate checkout keeps the token.');
    }

    private function assertCheckScript(string $run, string $where): void
    {
        foreach (['sudo', 'apt', 'curl', 'wget', 'setup-php'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $run, $where . ' calls ' . $forbidden . ' on a runner that allows none of it.');
        }

        // The runner has several PHP versions and a job user cannot switch: the check selects
        // php<major.minor> and puts a `php` link to it first on PATH for the later steps.
        self::assertStringContainsString('command -v "php${PHP_VERSION}"', $run, $where);
        self::assertStringContainsString('"${RUNNER_TEMP}/', $run, $where . ': the PATH directory must be under RUNNER_TEMP.');
        self::assertStringNotContainsString('GITHUB_WORKSPACE', $run, $where);
        self::assertStringContainsString('ln -sfn "${php_binary}" "${shim}/php"', $run, $where);
        self::assertStringContainsString('>> "${GITHUB_PATH}"', $run, $where);
        self::assertStringContainsString('php${PHP_VERSION} is not installed', $run, $where . ': a missing php<version> must fail with a message.');
        self::assertStringContainsString('composer --version failed', $run, $where . ': a composer that cannot report its version must fail with a message.');
        self::assertStringNotContainsString('${{', $run, $where);

        // php whose output a command substitution captures sends its warnings to stderr, and a
        // crash of it ends in a message, not a silent exit.
        self::assertStringContainsString('if ! installed="$(php -d display_errors=stderr -r ', $run, $where);
        self::assertStringNotContainsString('="$(php -r', $run, $where);
        self::assertStringContainsString('::error::php crashed', $run, $where);

        self::assertStringContainsString('extension_loaded', $run, $where);
        self::assertStringContainsString('PHP_MAJOR_VERSION', $run, $where);
        self::assertStringContainsString('Composer version 2.', $run, $where);
        self::assertStringContainsString('exit 1', $run, $where);
    }

    private function setupPhpIndex(WorkflowNode ...$steps): int
    {
        $index = 0;
        foreach ($steps as $step) {
            if (str_starts_with($step->child(self::USES)->text(), self::SETUP_PHP)) {
                return $index;
            }

            ++$index;
        }

        self::fail('The job has no setup-php step.');
    }

    private function normalised(string $condition): string
    {
        $words = explode(' ', str_replace(["\r", "\n", "\t"], ' ', $condition));

        return implode(' ', array_filter($words, static fn (string $word): bool => '' !== $word));
    }

    private function job(string $file, string $id): WorkflowNode
    {
        return WorkflowNode::ofFile($file)->child(self::JOBS, $id);
    }

    /** The whole steps of a job, as JSON, so that two jobs compare by every key of every step. */
    private function steps(string $file, string $id): string
    {
        $workflow = Yaml::parseFile($file);
        self::assertIsArray($workflow);
        $jobs = $workflow[self::JOBS] ?? null;
        self::assertIsArray($jobs);
        $definition = $jobs[$id] ?? null;
        self::assertIsArray($definition);

        return \Safe\json_encode($definition[self::STEPS] ?? []);
    }
}
