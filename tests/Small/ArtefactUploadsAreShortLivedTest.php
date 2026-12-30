<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * actionsqaci.artefactRetention: an artefact upload states that it is kept one or
 * two days, here and in the workflows consumers copy. The actions-qa release this
 * repository pins predates the rule.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class ArtefactUploadsAreShortLivedTest extends TestCase
{
    #[Test]
    public function everyUploadStatesOneOrTwoDays(): void
    {
        $root   = \dirname(__DIR__, 2);
        $judged = 0;
        $kept   = [];
        foreach (['.github/workflows', 'templates/github-actions'] as $directory) {
            foreach (\Safe\glob($root . '/' . $directory . '/*.{yml,yaml}', \GLOB_BRACE) as $file) {
                self::assertIsString($file);
                $workflow = Yaml::parseFile($file);
                self::assertIsArray($workflow);
                self::assertIsArray($workflow['jobs'] ?? null);
                foreach ($workflow['jobs'] as $job) {
                    self::assertIsArray($job);
                    $steps = $job['steps'] ?? [];
                    self::assertIsArray($steps);
                    foreach ($steps as $step) {
                        self::assertIsArray($step);
                        $uses = $step['uses'] ?? null;
                        if (!\is_string($uses) || !str_starts_with($uses, 'actions/upload-artifact')) {
                            continue;
                        }

                        ++$judged;
                        $with = $step['with'] ?? null;
                        $days = \is_array($with) ? ($with['retention-days'] ?? null) : null;
                        if (1 !== $days && 2 !== $days) {
                            $kept[] = substr($file, \strlen($root) + 1) . ': ' . $uses;
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(0, $judged);
        self::assertSame([], $kept);
    }
}
