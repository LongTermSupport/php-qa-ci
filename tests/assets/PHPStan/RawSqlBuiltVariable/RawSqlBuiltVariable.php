<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RawSqlBuiltVariable;

class Unrelated
{
    public function query(string $what): void {}
}

class Repository
{
    private const string ALL = 'SELECT * FROM t';

    public function appended(\PDO $pdo, string $id): void
    {
        $sql = 'SELECT * FROM t WHERE id = ';
        $sql .= $id;
        $pdo->query($sql);
    }

    public function assigned(\PDO $pdo, string $id): void
    {
        $interpolated = "SELECT * FROM {$id}";
        $pdo->prepare($interpolated);
        $formatted = sprintf('SELECT * FROM %s', $id);
        $pdo->exec(statement: $formatted);
        $joined = 'SELECT * FROM ' . $id;
        $callback = static function () use ($pdo, $joined): void {
            $pdo->query($joined);
        };
    }

    public function silent(\PDO $pdo, Unrelated $other, string $sql, string $id): void
    {
        $pdo->query($sql);
        $pdo->query(self::ALL);
        $plain = 'SELECT 1';
        $pdo->query($plain);
        $message = 'no';
        $message .= $id;
        $other->query($message);
        $later = 'SELECT 1';
        $pdo->query($later);
        $later .= $id;
    }

    public function sameNameElsewhere(\PDO $pdo, string $sql): void
    {
        $pdo->query($sql);
    }

    public function onOneLine(\PDO $pdo, string $id): void
    {
        $line = "DELETE FROM {$id}"; $pdo->exec($line);
    }
}
