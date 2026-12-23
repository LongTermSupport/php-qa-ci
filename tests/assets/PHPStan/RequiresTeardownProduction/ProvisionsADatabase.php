<?php

declare(strict_types=1);

namespace RequiresTeardownProduction;

use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\ScratchDatabase;
use PDO;

/**
 * Fixture: production code that calls an attributed creator and runs raw creation SQL.
 * The rule judges test code only, so none of this is reported.
 *
 * @internal
 */
final class ProvisionsADatabase
{
    public function provision(PDO $connection): ScratchDatabase
    {
        $connection->exec('CREATE DATABASE tenant_one');

        return ScratchDatabase::create();
    }
}
