<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: a shutdown function registered before the creation, so it cannot hold
 * the resource created after it.
 *
 * @internal
 */
final class RegistrarBeforeCreation
{
    public function testUsesADatabase(): void
    {
        register_shutdown_function(static function (): void {
        });

        $database = ScratchDatabase::create();
        $database->query();
    }
}
