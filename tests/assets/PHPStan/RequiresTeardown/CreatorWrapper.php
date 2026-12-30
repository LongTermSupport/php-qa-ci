<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use PDO;

/**
 * Fixture: a test helper that is itself an attributed creator. What it creates is its
 * caller's to release, so neither the creation inside it nor its raw SQL is reported.
 *
 * @internal
 */
final class CreatorWrapper
{
    #[RequiresTeardown('drop')]
    public static function freshDatabase(PDO $connection): ScratchDatabase
    {
        $connection->exec('CREATE DATABASE scratch_wrapped');

        return ScratchDatabase::create();
    }

    public function testUsesTheWrapper(PDO $connection): void
    {
        $database = self::freshDatabase($connection);

        try {
            $database->query();
        } finally {
            $database->drop();
        }
    }
}
