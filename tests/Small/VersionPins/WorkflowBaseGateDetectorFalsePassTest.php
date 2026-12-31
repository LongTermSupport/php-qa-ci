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
 * Workflows that run work behind a base that may be stale, each of which the check once passed.
 *
 * @internal
 */
#[CoversClass(WorkflowBaseGateDetector::class)]
#[UsesClass(WorkflowTriggerReader::class)]
#[UsesClass(WorkflowYamlText::class)]
#[Small]
final class WorkflowBaseGateDetectorFalsePassTest extends TestCase
{
    private const string HEAD = "on:\n  pull_request:\njobs:\n";

    private const string ENV = "        env:\n          BASE_REF: \${{ github.event.pull_request.base.ref }}\n";

    private const string RUN = "        run: git merge-base --is-ancestor \"origin/\${BASE_REF}\" HEAD\n";

    private const string NAMED = "      - name: Gate\n";

    private const string STEP = self::NAMED . self::ENV . self::RUN;

    private const string GATE_JOB = "  gate:\n    steps:\n" . self::STEP;

    private const string INSTALL = "      - run: composer install\n";

    private const string NEEDING = "  test:\n    needs: gate\n";

    private const string UNGATED = "  test:\n    steps:\n";

    #[Test]
    #[DataProvider('workflowsThatRunPastTheGate')]
    public function itIsReported(string $jobs): void
    {
        self::assertNotSame([], new WorkflowBaseGateDetector()->check(self::HEAD . $jobs));
    }

    /** @return iterable<string, array{string}> */
    public static function workflowsThatRunPastTheGate(): iterable
    {
        $steps = "    steps:\n" . self::INSTALL;

        yield 'always() after a failed gate' => [self::GATE_JOB . self::NEEDING . "    if: always()\n" . $steps];

        yield 'not cancelled after a failed gate' => [self::GATE_JOB . self::NEEDING . "    if: \${{ !cancelled() }}\n" . $steps];

        $inOneJob = static fn (string $step): array => [self::UNGATED . $step . self::INSTALL];

        yield 'the gate may fail' => $inOneJob(self::STEP . "        continue-on-error: true\n");

        yield 'the gate swallows its failure' => $inOneJob(self::NAMED . self::ENV . "        run: git merge-base --is-ancestor \"origin/\${BASE_REF}\" HEAD || true\n");

        yield 'the gate runs on push only' => $inOneJob("      - if: github.event_name == 'push'\n" . self::ENV . self::RUN);

        yield 'the gate skips pull requests' => $inOneJob("      - if: github.event_name != 'pull_request'\n" . self::ENV . self::RUN);

        yield 'the gate is switched off' => $inOneJob("      - if: false\n" . self::ENV . self::RUN);

        yield 'the gate is only echoed' => $inOneJob("      - run: echo 'git merge-base --is-ancestor github.event.pull_request.base.ref'\n");

        foreach (['composer -n install', 'composer --no-interaction install', 'composer i', 'composer run qa', 'bin/qa; echo done'] as $command) {
            yield $command => [self::GATE_JOB . self::UNGATED . '      - run: ' . $command . "\n"];
        }

        yield 'a folded always() after a failed gate' => [self::GATE_JOB . self::NEEDING . "    if: >-\n      always()\n" . $steps];

        yield 'the gate runs on push only, folded' => $inOneJob("      - if: >-\n          github.event_name == 'push'\n" . self::ENV . self::RUN);

        yield 'the gate failure is only echoed' => $inOneJob(self::NAMED . self::ENV . "        run: git merge-base --is-ancestor \"origin/\${BASE_REF}\" HEAD || echo behind\n");

        yield 'an install folded over two lines' => [self::GATE_JOB . self::UNGATED . "      - run: >\n          composer\n          install\n"];

        yield 'an install in a plain scalar over two lines' => [self::GATE_JOB . self::UNGATED . "      - run: composer\n          install\n"];

        yield 'an install folded after a blank line of its block' => [self::GATE_JOB . self::UNGATED . "      - run: >\n          echo\n\n          composer\n          install\n"];

        yield 'an install ahead of the gate on one folded line' => [self::UNGATED . self::NAMED . self::ENV . "        run: >\n          composer install &&\n          git merge-base --is-ancestor \"origin/\${BASE_REF}\" HEAD\n"];

        yield 'setup-php in capitals' => [self::GATE_JOB . self::UNGATED . "      - uses: Shivammathur/setup-php@v2\n"];

        yield 'steps through an alias' => [self::GATE_JOB . self::NEEDING . "    steps: &work\n" . self::INSTALL . "  again:\n    steps: *work\n"];

        yield 'a command through an alias' => [self::GATE_JOB . self::UNGATED . "      - run: *command\n"];

        yield 'a step name before the install claims to be the gate' => [self::UNGATED . "      - name: git merge-base --is-ancestor comes later\n        run: echo\n" . self::INSTALL . self::STEP];
    }

    /** A gate that is written but cannot stop is said to be that, not to be missing. */
    #[Test]
    public function aGateThatCannotStopIsNamedAsSuch(): void
    {
        $problems = new WorkflowBaseGateDetector()->check(self::HEAD . self::UNGATED . "      - if: false\n" . self::ENV . self::RUN . self::INSTALL);

        self::assertCount(1, $problems);
        self::assertStringContainsString('cannot stop a run', $problems[0]);
    }

    #[Test]
    #[DataProvider('workflowsThatStayGated')]
    public function itStillPasses(string $jobs): void
    {
        self::assertSame([], new WorkflowBaseGateDetector()->check(self::HEAD . $jobs));
    }

    /** @return iterable<string, array{string}> */
    public static function workflowsThatStayGated(): iterable
    {
        $steps = "    steps:\n" . self::INSTALL;

        yield 'always() that asks for the gate result' => [self::GATE_JOB . self::NEEDING . "    if: always() && needs.gate.result == 'success'\n" . $steps];

        yield 'a folded condition that rejects a failed gate' => [self::GATE_JOB . self::NEEDING . "    if: >-\n      !cancelled() &&\n      needs.gate.result != 'failure'\n" . $steps];

        yield 'a gate for pull requests only' => [self::UNGATED . "      - if: github.event_name == 'pull_request'\n" . self::ENV . self::RUN . self::INSTALL];

        yield 'another step may fail' => [self::UNGATED . self::STEP . "      - run: echo\n        continue-on-error: true\n" . self::INSTALL];

        yield 'a gate that exits when behind' => [self::UNGATED . self::NAMED . self::ENV . "        run: |\n          if ! git merge-base --is-ancestor \"origin/\${BASE_REF}\" HEAD; then\n            echo behind\n            exit 1\n          fi\n" . self::INSTALL];
    }
}
