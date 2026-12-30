<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\VersionPins;

use LTS\PHPQA\VersionPins\WorkflowBaseGateDetector;
use LTS\PHPQA\VersionPins\WorkflowTriggerReader;
use LTS\PHPQA\VersionPins\WorkflowYamlText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A key written twice at the top of a workflow (`jobs:`, `on:`) or a job id written twice under
 * `jobs:` is rejected by GitHub, and YAML parsers disagree on which copy wins. Judging the first
 * copy only would pass the second unread, so the workflow is reported by name instead.
 *
 * @internal
 */
#[CoversClass(WorkflowBaseGateDetector::class)]
#[UsesClass(WorkflowTriggerReader::class)]
#[UsesClass(WorkflowYamlText::class)]
#[Small]
final class WorkflowBaseGateDetectorDuplicateKeyTest extends TestCase
{
    private const string TWICE = 'more than once';

    private const string JOBS_NAMED = '`jobs`';

    private const string PULL_REQUEST = 'pull_request';

    private const string JOBS_LINE = "jobs:\n";

    private const string GATE_STEP = "      - env:\n          BASE_REF: \${{ github.event.pull_request.base.ref }}\n        run: git merge-base --is-ancestor \"origin/\${BASE_REF}\" \"\${HEAD_SHA}\"\n";

    private const string EXPENSIVE_STEP = "      - run: composer install\n";

    private const string GATE_JOB = "  base-gate:\n    steps:\n" . self::GATE_STEP;

    private const string GATED_JOB = "  qa:\n    needs: [base-gate]\n    steps:\n" . self::EXPENSIVE_STEP;

    private const string GATELESS_JOB = "  deploy:\n    steps:\n" . self::EXPENSIVE_STEP;

    private const string BASE_GATE_ID = '"base-gate"';

    #[Test]
    #[DataProvider('pullRequestEvents')]
    public function aSecondJobsKeyIsReportedWhateverOrderTheJobsComeIn(string $event): void
    {
        $gatedFirst    = $this->head($event) . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB . self::JOBS_LINE . self::GATELESS_JOB;
        $gatelessFirst = $this->head($event) . self::JOBS_LINE . self::GATELESS_JOB . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB;

        foreach ([$gatedFirst, $gatelessFirst] as $yaml) {
            $findings = $this->check($yaml);

            self::assertCount(1, $findings);
            self::assertStringContainsString(self::TWICE, $findings[0]);
            self::assertStringContainsString(self::JOBS_NAMED, $findings[0]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function pullRequestEvents(): iterable
    {
        yield self::PULL_REQUEST => [self::PULL_REQUEST];

        yield 'pull_request_target' => ['pull_request_target'];
    }

    #[Test]
    #[DataProvider('secondJobsKeysWithAValue')]
    public function aSecondJobsKeyThatHasAValueOnItsOwnLineIsReportedToo(string $second): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB . $second;

        $findings = $this->check($yaml);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString(self::JOBS_NAMED, $findings[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function secondJobsKeysWithAValue(): iterable
    {
        yield 'a flow mapping' => ["jobs: {deploy: {steps: [{run: composer install}]}}\n"];

        yield 'an empty flow mapping' => ["jobs: {}\n"];

        yield 'an anchored block' => ["jobs: &second\n  deploy:\n    steps:\n" . self::EXPENSIVE_STEP];

        yield 'an alias' => ["jobs: *second\n"];

        yield 'a spaced key with a flow mapping' => ["jobs : {deploy: {}}\n"];

        yield 'a single-quoted key' => ["'jobs':\n" . self::GATELESS_JOB];

        yield 'a tab before the colon' => ["jobs\t:\n" . self::GATELESS_JOB];

        yield 'a tab after the colon' => ["jobs:\t{}\n"];
    }

    #[Test]
    public function aSecondJobsKeyIsNamedEvenWhenTheFirstCannotBeRead(): void
    {
        $findings = $this->check($this->head(self::PULL_REQUEST) . "jobs: *first\njobs: {}\n");

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString(self::JOBS_NAMED, $findings[0]);
    }

    #[Test]
    public function aSecondOnKeyIsReportedEvenWhenTheFirstTriggerCannotBeRead(): void
    {
        $findings = $this->check("on: *trigger\non:\n  pull_request:\njobs:\n" . self::GATE_JOB . self::GATED_JOB);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString('`on`', $findings[0]);
    }

    #[Test]
    public function jobIdsThatOnlyLookEqualAsNumbersAreNotADuplicate(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . "  1:\n    steps:\n" . self::GATE_STEP . "  01:\n    needs: [1]\n    steps:\n" . self::EXPENSIVE_STEP;

        self::assertSame([], $this->check($yaml));
    }

    #[Test]
    public function aSecondQuotedJobsKeyIsReportedToo(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB . "\"jobs\" :\n" . self::GATELESS_JOB;

        $findings = $this->check($yaml);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
    }

    #[Test]
    #[DataProvider('twoOnKeys')]
    public function aSecondOnKeyIsReportedWhicheverTriggerComesFirst(string $on): void
    {
        $findings = $this->check($on . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString('`on`', $findings[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function twoOnKeys(): iterable
    {
        yield 'pull_request first' => ["on:\n  pull_request:\non:\n  push:\n"];

        yield 'push first' => ["on:\n  push:\non:\n  pull_request:\n"];

        yield 'the second one quoted and spaced' => ["on:\n  pull_request:\n\"on\" :\n  push:\n"];

        yield 'the second one single-quoted' => ["on:\n  pull_request:\n'on':\n  push:\n"];

        yield 'a tab before the second colon' => ["on:\n  pull_request:\non\t:\n  push:\n"];

        yield 'a tab after the second colon' => ["on:\n  pull_request:\non:\tpush\n"];
    }

    #[Test]
    public function aSecondGateJobWithTheSameIdIsReported(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . self::GATE_JOB . "  base-gate:\n    steps:\n      - run: echo again\n" . self::GATED_JOB;

        $findings = $this->check($yaml);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString(self::BASE_GATE_ID, $findings[0]);
    }

    #[Test]
    public function aGatelessJobWrittenTwiceIsReportedByItsId(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . "jobs:\n  qa:\n    steps:\n" . self::EXPENSIVE_STEP . "  qa:\n    steps:\n" . self::EXPENSIVE_STEP;

        $findings = $this->check($yaml);

        self::assertCount(1, $findings);
        self::assertStringContainsString(self::TWICE, $findings[0]);
        self::assertStringContainsString('"qa"', $findings[0]);
    }

    #[Test]
    public function aJobsKeyThatIsOnlyTextInsideARunBlockIsNotASecondKey(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB . "      - run: |\n          jobs:\n          on:\n";

        self::assertSame([], $this->check($yaml));
    }

    #[Test]
    public function aJobsKeyThatIsOnlyACommentIsNotASecondKey(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . "# jobs:\njobs:\n" . self::GATE_JOB . self::GATED_JOB;

        self::assertSame([], $this->check($yaml));
    }

    #[Test]
    public function aSecondJobsKeyInAWorkflowThatIsNotOnAPullRequestIsNotReported(): void
    {
        $yaml = "on:\n  push:\njobs:\n" . self::GATELESS_JOB . self::JOBS_LINE . self::GATELESS_JOB;

        self::assertSame([], $this->check($yaml));
    }

    #[Test]
    public function twoDifferentJobIdsAreNotADuplicate(): void
    {
        $yaml = $this->head(self::PULL_REQUEST) . self::JOBS_LINE . self::GATE_JOB . self::GATED_JOB;

        self::assertSame([], $this->check($yaml));
    }

    private function head(string $event): string
    {
        return "on:\n  " . $event . ":\n";
    }

    /** @return list<string> */
    private function check(string $yaml): array
    {
        return new WorkflowBaseGateDetector()->check($yaml);
    }
}
