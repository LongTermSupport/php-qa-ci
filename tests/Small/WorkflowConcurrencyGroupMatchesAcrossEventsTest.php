<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * #572 (actionsqaci.eventConcurrencyKey): `github.head_ref` is a bare branch name
 * and is empty on a push, where `github.ref` is the full ref, so a group falling
 * back to it puts the two runs of one branch in two groups.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class WorkflowConcurrencyGroupMatchesAcrossEventsTest extends TestCase
{
    #[Test]
    public function aGroupNamedByTheHeadBranchFallsBackToTheBranchName(): void
    {
        $root   = \dirname(__DIR__, 2);
        $judged = 0;
        $split  = [];
        foreach (['.github/workflows', 'templates/github-actions'] as $directory) {
            foreach (\Safe\glob($root . '/' . $directory . '/*.{yml,yaml}', \GLOB_BRACE) as $file) {
                self::assertIsString($file);
                $workflow = Yaml::parseFile($file);
                self::assertIsArray($workflow);
                $concurrency = $workflow['concurrency'] ?? null;
                $group       = \is_array($concurrency) ? ($concurrency['group'] ?? null) : $concurrency;
                if (!\is_string($group) || !str_contains($group, 'github.head_ref')) {
                    continue;
                }

                ++$judged;
                if (!str_contains($group, 'github.head_ref || github.ref_name')) {
                    $split[] = substr($file, \strlen($root) + 1) . ': ' . $group;
                }
            }
        }

        self::assertGreaterThan(0, $judged);
        self::assertSame([], $split);
    }
}
