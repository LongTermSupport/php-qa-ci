<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: a finally that releases, but ends before the creation it would have to
 * cover.
 *
 * @internal
 */
final class FinallyBeforeCreation
{
    public function testUsesADatabase(ScratchDatabase $earlier): void
    {
        try {
            $earlier->query();
        } finally {
            $earlier->drop();
        }

        $database = ScratchDatabase::create();
        $database->query();
    }
}
