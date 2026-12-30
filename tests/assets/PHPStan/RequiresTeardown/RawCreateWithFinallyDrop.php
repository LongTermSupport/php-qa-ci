<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use PDO;

/**
 * Fixture: raw SQL creation released on every exit: a finally holding the drop, a
 * finally calling a configured teardown method, and a setUp()/tearDown() pair.
 *
 * @internal
 */
final class RawCreateWithFinallyDrop
{
    private PDO $connection;

    protected function setUp(): void
    {
        $this->connection->exec('CREATE DATABASE scratch_shared');
    }

    protected function tearDown(): void
    {
        $this->connection->exec('DROP DATABASE scratch_shared');
    }

    public function testCreatesADatabase(PDO $connection): void
    {
        $connection->exec('CREATE DATABASE scratch_one');

        try {
            $connection->query('SELECT 1');
        } finally {
            $connection->exec('DROP DATABASE IF EXISTS scratch_one');
        }
    }

    public function testCreatesASchema(PDO $connection): void
    {
        $connection->exec('CREATE SCHEMA scratch_two');

        try {
            $connection->query('SELECT 1');
        } finally {
            $this->dropDatabase($connection);
        }
    }

    private function dropDatabase(PDO $connection): void
    {
        $connection->query('SELECT 1');
    }
}
