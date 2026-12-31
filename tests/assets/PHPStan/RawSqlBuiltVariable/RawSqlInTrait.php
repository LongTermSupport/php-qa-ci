<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RawSqlBuiltVariable;

trait FindsById
{
    public function find(\PDO $pdo, string $id): void
    {
        $sql = 'SELECT * FROM t WHERE id = ' . $id;
        $pdo->query($sql);
    }
}

class Users
{
    use FindsById;
}

class Orders
{
    use FindsById;
}
