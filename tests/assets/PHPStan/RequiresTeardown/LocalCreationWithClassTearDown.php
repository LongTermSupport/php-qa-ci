<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: the class's tearDown() calls the teardown, but the test method creates
 * its own resource, which that tearDown() never sees.
 *
 * @internal
 */
final class LocalCreationWithClassTearDown
{
    private ?ScratchDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testUsesADatabase(): void
    {
        $database = ScratchDatabase::create();
        $database->query();
    }
}
