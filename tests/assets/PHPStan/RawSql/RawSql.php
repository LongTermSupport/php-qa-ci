<?php

declare(strict_types=1);

namespace Doctrine\DBAL {
    /** The two DBAL methods' owner, declared here because this package does not require DBAL. */
    class Connection
    {
        public function executeQuery(string $sql): void {}

        public function executeStatement(string $sql): void {}

        public function prepare(string $sql): void {}

        public function fetchOne(string $query): void {}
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

    function run(\PDO $pdo, ?\PDO $maybe, \mysqli $mysqli, Connection $dbal, AppConnection $app, Unrelated $other, mixed $unknown, string $id, string $method, \mysqli|false $connected, \PDO|Connection $either, \PDO|Unrelated $perhaps, \PDO&\Countable $doubled): void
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
        $connected->query('SELECT ' . $id);
        $either->prepare('SELECT ' . $id);
        $doubled->query('SELECT ' . $id);
        $dbal->executeQuery(params: [$id], sql: 'SELECT ' . $id);
        $dbal->fetchOne('SELECT ' . $id);
        $pdo->query("SELECT * FROM t WHERE id = {$id}");
        $mysqli->query("SELECT * FROM $id");
        $pdo->query(sprintf('SELECT * FROM %s', $id));
        $pdo->query(\sprintf('SELECT * FROM %s', $id));
        $dbal->executeQuery(\Safe\sprintf('SELECT * FROM %s', $id));
        $pdo->prepare(vsprintf('SELECT * FROM %s', [$id]));
        $pdo->query($id .= ' LIMIT 1');
        $pdo->query(implode(' ', ['SELECT', $id]));
        $pdo->prepare(str_replace('{id}', $id, 'SELECT {id}'));
        $pdo->query(strtr('SELECT {id}', ['{id}' => $id]));
        $pdo->query(join(' ', ['SELECT', $id]));

        // None of these fires.
        $pdo->query("SELECT 1");
        $other->prepare("SELECT {$id}");
        $dbal->executeQuery($id, ["%{$id}%", sprintf('%s', $id)]);
        $dbal->executeQuery($id, ['q' => '%' . $id . '%']);
        $mysqli->execute_query($id, ['%' . $id]);
        $dbal->executeQuery(params: ['%' . $id], sql: $id);
        $perhaps->prepare('a' . $id);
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
