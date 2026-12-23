<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: the teardown is called, but only when nothing before it throws.
 *
 * @internal
 */
final class ReleasedOnlyOnSuccess
{
    public function testUsesADatabase(): void
    {
        $database = ScratchDatabase::create();
        $database->query();
        $database->drop();
    }
}
