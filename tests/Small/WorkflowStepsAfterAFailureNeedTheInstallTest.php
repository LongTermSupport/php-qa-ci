<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Tests\Support\WorkflowNode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Defence for the class "a step that outlives a failed job runs an installed tool that was never
 * installed".
 *
 * A step whose condition includes `!cancelled()` or `always()` still runs when an early step, such
 * as the up-to-date check, has failed the job. One that then runs a command from the Composer bin
 * directory meets the runner's own PHP and no vendor tree, and its error buries the real one. Such a
 * step also requires the install to have succeeded.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class WorkflowStepsAfterAFailureNeedTheInstallTest extends TestCase
{
    /** This repository. */
    private const string ROOT = __DIR__ . '/../..';

    /**
     * The workflows this repository runs and ships.
     *
     * @var list<string>
     */
    private const array WORKFLOWS = [
        '/templates/github-actions/php-qa-ci.yml',
        '/templates/github-actions/qa-autofix.yml',
        '/.github/workflows/qa.yml',
    ];

    /** What the condition of such a step must also say. */
    private const string INSTALLED = "steps.locate.outcome == 'success'";

    #[Test]
    public function aStepThatRunsAnInstalledToolAfterAFailureRequiresTheInstall(): void
    {
        $unguarded = [];
        foreach (self::WORKFLOWS as $workflow) {
            $unguarded = [...$unguarded, ...$this->unguarded($workflow, WorkflowNode::ofFile(self::ROOT . $workflow))];
        }

        self::assertSame([], $unguarded);
    }

    #[Test]
    public function theGuardNamesAnUnguardedStepAndPassesAGuardedOne(): void
    {
        $workflow = WorkflowNode::ofYaml(<<<'YAML'
            jobs:
              qa:
                steps:
                  - name: unguarded
                    if: ${{ !cancelled() }}
                    run: '"$(composer config bin-dir)/tool"'
                  - name: guarded
                    if: ${{ always() && steps.locate.outcome == 'success' }}
                    run: '"$(composer config bin-dir)/tool"'
                  - name: stops with the job
                    run: '"$(composer config bin-dir)/tool"'
            YAML);

        self::assertSame(['w: unguarded'], $this->unguarded('w', $workflow));
    }

    /** @return list<string> "workflow: step" for each step that needs the install and does not require it */
    private function unguarded(string $name, WorkflowNode $workflow): array
    {
        $found = [];
        foreach ($workflow->child('jobs')->entries() as $job) {
            foreach ($job->child('steps')->items() as $step) {
                $condition = $step->child('if')->text();
                if (
                    (str_contains($condition, '!cancelled()') || str_contains($condition, 'always()'))
                    && str_contains($step->child('run')->text(), 'composer config bin-dir')
                    && !str_contains($condition, self::INSTALLED)
                ) {
                    $found[] = $name . ': ' . $step->child('name')->text();
                }
            }
        }

        return $found;
    }
}
