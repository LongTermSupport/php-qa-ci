<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use PDO;

/**
 * Fixture: raw creation SQL whose finally calls a helper, wipe(), that is a release only
 * when it is configured as a raw teardown method.
 *
 * @internal
 */
final class RawCreateWithHelperTeardown
{
    public function testCreatesADatabase(PDO $connection): void
    {
        $connection->exec('CREATE DATABASE scratch');

        try {
            $connection->query('SELECT 1');
        } finally {
            $this->wipe($connection);
        }
    }

    private function wipe(PDO $connection): void
    {
        $connection->query('SELECT 1');
    }
}
