<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use PDO;

/**
 * Fixture: test code that creates a database and a schema with raw SQL and never
 * drops them.
 *
 * @internal
 */
final class RawCreateWithoutTeardown
{
    public function testCreatesADatabase(PDO $connection): void
    {
        $connection->exec('CREATE DATABASE scratch_one');
    }

    public function testCreatesASchema(PDO $connection, string $name): void
    {
        $connection->exec("create schema if not exists {$name}");
    }
}
