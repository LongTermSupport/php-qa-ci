<?php

declare(strict_types=1);

namespace Doctrine\DBAL {
    /** The two DBAL methods' owner, declared here because this package does not require DBAL. */
    class Connection
    {
        public function executeQuery(string $sql): void {}

        public function executeStatement(string $sql): void {}

        public function prepare(string $sql): void {}
    }
}

namespace LTS\PHPQA\Tests\Assets\PHPStan\RawSql {

    use Doctrine\DBAL\Connection;

    class AppConnection extends Connection {}

    class Unrelated
    {
        public function prepare(string $what): void {}

        public function query(string $what): void {}

        public function executeQuery(string $what): void {}
    }

    function run(\PDO $pdo, ?\PDO $maybe, \mysqli $mysqli, Connection $dbal, AppConnection $app, Unrelated $other, mixed $unknown, string $id, string $method): void
    {
        $pdo->prepare('SELECT ' . $id);
        $pdo->query('SELECT ' . $id);
        $pdo->exec('DELETE ' . $id);
        $maybe?->query('SELECT ' . $id);
        $mysqli->query('SELECT ' . $id);
        $mysqli->prepare('SELECT ' . $id);
        $mysqli->real_query('SELECT ' . $id);
        $mysqli->multi_query('SELECT ' . $id);
        $mysqli->execute_query('SELECT ' . $id);
        $dbal->executeQuery('SELECT ' . $id);
        $dbal->ExecuteStatement('DELETE ' . $id);
        $app->prepare(trim('SELECT ' . $id));

        // None of these fires.
        $pdo->prepare('SELECT ?');
        $dbal->executeQuery($id);
        $pdo->quote('a' . $id);
        $other->prepare('a' . $id);
        $other->query('a' . $id);
        $other->executeQuery('a' . $id);
        $unknown->prepare('a' . $id);
        $pdo->{$method}('a' . $id);
        $dbal->executeQuery(...);
    }
}
