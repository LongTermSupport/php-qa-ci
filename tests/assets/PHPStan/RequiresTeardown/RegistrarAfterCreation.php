<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: a shutdown function registered right after the creation releases the
 * resource even when the run is cut short.
 *
 * @internal
 */
final class RegistrarAfterCreation
{
    public function testUsesADatabase(): void
    {
        $database = ScratchDatabase::create();
        register_shutdown_function(static function () use ($database): void {
            $database->drop();
        });

        $database->query();
    }
}
