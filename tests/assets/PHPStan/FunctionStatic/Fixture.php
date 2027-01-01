<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\FunctionStatic;

final class Fixture
{
    private static int $calls = 0;

    public function remembers(): int
    {
        static $count = 0;

        return ++$count;
    }

    public function doesNot(): int
    {
        $double = static fn (int $value): int => $value * 2;

        return $double(++self::$calls);
    }
}
