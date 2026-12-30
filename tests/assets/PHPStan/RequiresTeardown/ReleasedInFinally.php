<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: every creation is released in a finally that ends after it, directly, on
 * the creator's own class for a static teardown, or through a method of the class.
 *
 * @internal
 */
final class ReleasedInFinally
{
    public function testUsesADatabase(): void
    {
        $database = ScratchDatabase::create();

        try {
            $database->query();
        } finally {
            $database->drop();
        }
    }

    public function testMakesADirectory(): void
    {
        try {
            TempDirectory::make();
        } finally {
            TempDirectory::remove('/tmp/scratch');
        }
    }

    public function testStartsAProcess(): void
    {
        $process = new StartedProcess();

        try {
            $process->stop();
        } finally {
            $this->cleanUp($process);
        }
    }

    private function cleanUp(StartedProcess $process): void
    {
        $process->stop();
    }
}
