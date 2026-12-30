<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: test code that creates resources and never releases them. Every creation
 * is reported: a static creator, a creator constructor and a static teardown alike.
 *
 * @internal
 */
final class NeverReleased
{
    public function testUsesADatabase(): void
    {
        $database = ScratchDatabase::create();
        $database->query();
    }

    public function testStartsAProcess(): void
    {
        new StartedProcess();
    }

    public function testMakesADirectory(): void
    {
        TempDirectory::make();
    }

    public function testUsesAPlainHelper(): void
    {
        BootedKernel::plain();
    }

    public function testBootsAKernel(): void
    {
        BootedKernel::boot();
    }
}
