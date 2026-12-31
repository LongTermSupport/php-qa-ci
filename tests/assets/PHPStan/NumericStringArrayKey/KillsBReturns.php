<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Values returned and yielded where there is nothing to declare them by. */
final class KillsBReturns
{
    /** @return \Generator<int, int> */
    public function aYieldWithNoValue(): \Generator
    {
        yield;
    }

    /** @return \Generator<int, array<string, int>>|\stdClass */
    public function aYieldWhereNoGeneratorIsCertain(string $name): object
    {
        $map        = [];
        $map[$name] = 1;
        yield $map;
    }
}

$killsBScript = ['a' => 1];

return $killsBScript;
