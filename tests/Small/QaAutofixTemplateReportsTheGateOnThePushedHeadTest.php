<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Tests\Support\WorkflowNode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Defence for the class "a pull request head that carries none of the gate's result".
 *
 * The autofix job pushes with the default token, and a push made with that token starts no
 * workflow run. The gate validates the fixed tip inside the run that pushed it, but a check
 * belongs to the commit its run started on, so the auto-fix commit shows no check and a required
 * one never arrives. The template therefore has the gate record the commit it checked out, and a
 * job of its own post a commit status for that commit under the gate's name. That job holds the
 * one scope it needs, runs none of the project's code, and receives every value as an
 * environment variable, never as text substituted into the script it runs.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class QaAutofixTemplateReportsTheGateOnThePushedHeadTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../templates/github-actions/qa-autofix.yml';

    private const string NAME = 'name';

    private const string STEPS = 'steps';

    private const string RUN = 'run';

    private const string ENV = 'env';

    private const string RUNS_ON = 'runs-on';

    private const string NEEDS = 'needs';

    private const string CONDITION = 'if';

    private const string GATE = 'gate';

    private const string ARM_GATE = 'gate-arm64';

    private const string STATUS_JOB = 'gate-status';

    private const string EXPRESSION = '${{';

    private const string SHA_OUTPUT = '${{ steps.tip.outputs.sha }}';

    private const string GATE_SHA = 'needs.gate.outputs.sha';

    #[Test]
    public function theGateRecordsTheCommitItCheckedOutRightAfterTheCheckout(): void
    {
        $gate  = $this->job(self::GATE);
        $steps = $gate->child(self::STEPS)->items();

        self::assertSame(self::SHA_OUTPUT, $gate->child('outputs', 'sha')->string(), 'the gate job does not publish the commit it checked out');
        self::assertStringStartsWith('actions/checkout@', $steps[0]->child('uses')->text(), 'the first step of the gate is not its checkout');
        self::assertSame('tip', $steps[1]->child('id')->string(), 'the step after the checkout is not the one that records the commit');
        self::assertStringContainsString('git rev-parse HEAD', $steps[1]->child(self::RUN)->text());
        self::assertStringContainsString('GITHUB_OUTPUT', $steps[1]->child(self::RUN)->text());
    }

    #[Test]
    public function aJobOfItsOwnPostsTheStatusAfterTheGate(): void
    {
        $job = $this->job(self::STATUS_JOB);

        self::assertSame([self::GATE, self::ARM_GATE], $job->child(self::NEEDS)->strings(), 'the status job does not wait for both gate legs');
    }

    #[Test]
    public function theStatusJobHoldsTheStatusesScopeAndNothingElse(): void
    {
        $permissions = $this->job(self::STATUS_JOB)->child('permissions');

        self::assertSame(['statuses'], $permissions->keys());
        self::assertSame('write', $permissions->child('statuses')->string());
    }

    #[Test]
    public function theStatusJobRunsNoActionAndNoProjectCode(): void
    {
        $steps = $this->job(self::STATUS_JOB)->child(self::STEPS)->items();

        self::assertNotSame([], $steps, 'the status job has no steps');
        foreach ($steps as $step) {
            self::assertFalse($step->has('uses'), 'the status job runs an action, which may check the project out or run its code');
            self::assertStringNotContainsString(self::EXPRESSION, $step->child(self::RUN)->text(), 'a value is substituted into the script; pass it as an environment variable');
        }
    }

    #[Test]
    public function theStatusIsPostedOnlyForAPullRequestFromThisRepositoryWhoseCheckedOutCommitIsNotTheOneTheRunStartedOn(): void
    {
        $condition = \Safe\preg_replace('/\s+/', ' ', $this->job(self::STATUS_JOB)->child(self::CONDITION)->text());

        self::assertSame(
            "\${{ !cancelled() && github.event_name == 'pull_request'"
            . ' && github.event.pull_request.head.repo.full_name == github.repository'
            . ' && ' . self::GATE_SHA . " != ''"
            . ' && ' . self::GATE_SHA . ' != github.event.pull_request.head.sha }}',
            $condition,
        );
    }

    #[Test]
    public function theStatusJobIsOneStepWithNothingToSwallowAFailureOrRunSomethingElse(): void
    {
        $job = $this->job(self::STATUS_JOB);

        self::assertSame([self::NAME, self::NEEDS, self::CONDITION, self::RUNS_ON, 'permissions', self::STEPS], $job->keys(), 'the status job carries a key that changes how it runs or fails');
        self::assertCount(1, $job->child(self::STEPS)->items(), 'the status job runs more than the one step that posts the status');
        self::assertSame([self::NAME, self::ENV, self::RUN], $job->child(self::STEPS, 0)->keys(), 'the status step carries a condition or an error-handling key');
        self::assertStringContainsString('set -euo pipefail', $job->child(self::STEPS, 0, self::RUN)->text());
        self::assertStringNotContainsString('||', $job->child(self::STEPS, 0, self::RUN)->text(), 'the script tolerates a failure of the call that posts the status');
    }

    #[Test]
    public function theStepThatRecordsTheCommitIsNeverSkipped(): void
    {
        self::assertSame([self::NAME, 'id', self::RUN], $this->job(self::GATE)->child(self::STEPS, 1)->keys(), 'the step that records the commit carries a condition or an error-handling key');
    }

    #[Test]
    public function theStepThatRecordsTheCommitRecordsTheCheckedOutHeadAndNothingElse(): void
    {
        $run = $this->job(self::GATE)->child(self::STEPS, 1, self::RUN)->text();

        self::assertSame('echo "sha=$(git rev-parse HEAD)" >> "$GITHUB_OUTPUT"', trim($run), 'the step records something other than the commit the checkout left, or does more than record it');
    }

    #[Test]
    public function theGateJobCarriesNoKeyThatChangesHowItRunsOrFails(): void
    {
        self::assertSame(
            [self::NAME, self::NEEDS, self::CONDITION, self::RUNS_ON, self::ENV, 'outputs', self::STEPS],
            $this->job(self::GATE)->keys(),
            'the gate job carries a key such as continue-on-error, which lets a failed gate report success',
        );
        self::assertSame(
            [self::NAME, self::NEEDS, self::CONDITION, self::RUNS_ON, self::ENV, self::STEPS],
            $this->job(self::ARM_GATE)->keys(),
            'the arm64 gate job carries a key such as continue-on-error, which lets a failed gate report success',
        );
    }

    #[Test]
    public function theStatusScriptIsExactlyTheOneThatPostsTheGatesResult(): void
    {
        $expected = <<<'SCRIPT_WRAP'
            set -euo pipefail
            case "${ARM64_RESULT}" in
              success | skipped) ARM64_PASSED=true ;;
              *) ARM64_PASSED=false ;;
            esac
            STATE=failure
            if [ "${GATE_RESULT}" = "success" ] && [ "${ARM64_PASSED}" = "true" ]; then
              STATE=success
            fi
            for NAME in "${CONTEXT}" "${ARM64_CONTEXT}"; do
              CONTEXT_STATE="${STATE}"
              DESCRIPTION="Read-only qa on the auto-fixed commit, every leg: ${GATE_RESULT} (arm64: ${ARM64_RESULT})"
              # A skipped arm64 leg (CI_ARM_LEG is 'off') passes under its own name, so a
              # protection that requires the arm64 check is not left waiting for it.
              if [ "${NAME}" = "${ARM64_CONTEXT}" ] && [ "${ARM64_RESULT}" = "skipped" ]; then
                CONTEXT_STATE=success
                DESCRIPTION="arm64 leg off (CI_ARM_LEG)"
              fi
              gh api --method POST "repos/${REPOSITORY}/statuses/${SHA}" \
                -f state="${CONTEXT_STATE}" \
                -f context="${NAME}" \
                -f description="${DESCRIPTION}" \
                -f target_url="${RUN_URL}"
            done
            SCRIPT_WRAP;

        self::assertSame($expected, trim($this->job(self::STATUS_JOB)->child(self::STEPS, 0, self::RUN)->text()), 'the status script differs from the one that was verified; a change such as `set +e`, `; true` or a pipe can post success for a failed gate');
    }

    #[Test]
    public function theStatusIsPostedForTheCheckedOutCommitUnderTheGatesNameAndOnlyASuccessfulGateIsSuccess(): void
    {
        $step = $this->job(self::STATUS_JOB)->child(self::STEPS, 0);
        $run  = $step->child(self::RUN)->text();

        self::assertSame('${{ needs.gate.result }}', $step->child(self::ENV, 'GATE_RESULT')->string());
        self::assertSame('${{ ' . self::GATE_SHA . ' }}', $step->child(self::ENV, 'SHA')->string());
        self::assertSame('${{ github.token }}', $step->child(self::ENV, 'GH_TOKEN')->string());
        self::assertStringContainsString('gh api --method POST "repos/${REPOSITORY}/statuses/${SHA}"', $run);
        self::assertSame('${{ needs.gate-arm64.result }}', $step->child(self::ENV, 'ARM64_RESULT')->string());
        self::assertMatchesRegularExpression('/success \| skipped\) ARM64_PASSED=true ;;\n\s*\*\) ARM64_PASSED=false ;;\n\s*esac\nSTATE=failure\nif \[ "\$\{GATE_RESULT\}" = "success" \] && \[ "\$\{ARM64_PASSED\}" = "true" \]; then\n\s*STATE=success\nfi/', $run, 'only a gate whose result is success, with an arm64 leg that succeeded or was skipped, may post success');
        self::assertStringContainsString('state="${CONTEXT_STATE}"', $run);
        self::assertStringContainsString('DESCRIPTION="arm64 leg off (CI_ARM_LEG)"', $run, 'a skipped arm64 leg posts a success status under its own name');
        self::assertStringContainsString('context="${NAME}"', $run);
    }

    #[Test]
    public function theStatusContextIsTheNameTheGateJobReports(): void
    {
        // Each leg is a job with a constant name; the x86_64 leg's is the one to require.
        $name = $this->job(self::GATE)->child(self::NAME)->string();

        self::assertNotNull($name, 'the gate job has no name');
        self::assertSame($name, $this->job(self::STATUS_JOB)->child(self::STEPS, 0, self::ENV, 'CONTEXT')->string(), 'a rename of the gate leaves the status under a name nothing requires');
        self::assertSame(
            $this->job(self::ARM_GATE)->child(self::NAME)->string(),
            $this->job(self::STATUS_JOB)->child(self::STEPS, 0, self::ENV, 'ARM64_CONTEXT')->string(),
            "the arm64 leg's check is not posted for an auto-fixed commit, so a protection that requires it waits for ever",
        );
    }

    private function job(string $id): WorkflowNode
    {
        return WorkflowNode::ofFile(self::TEMPLATE)->child('jobs', $id);
    }
}
