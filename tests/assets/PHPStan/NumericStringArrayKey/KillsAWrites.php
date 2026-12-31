<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Element writes by every operator, hand-overs that shift a depth, and `global` naming several variables. */
final class KillsAWrites
{
    /** @var array<string, int> */
    private array $byName = [];

    /** @return array<string, int> */
    public function preIncrement(string $key): array
    {
        $map = [];
        ++$map[$key];

        return $map;
    }

    /** @return array<string, int> */
    public function preDecrement(string $key): array
    {
        $map = [];
        --$map[$key];

        return $map;
    }

    /** @return array<string, int> */
    public function postIncrement(string $key): array
    {
        $map = [];
        $map[$key]++;

        return $map;
    }

    /** @return array<string, int> */
    public function postDecrement(string $key): array
    {
        $map = [];
        $map[$key]--;

        return $map;
    }

    /** @return array<string, int> */
    public function boundByReference(string $key, int $value): array
    {
        $map       = [];
        $map[$key] = &$value;

        return $map;
    }

    /** @return array<int, array<string, int>> */
    public function nestedInALiteral(string $key): array
    {
        $map = ['a' => [$key => 1]];

        return $map;
    }

    /** @return array<int, array<string, int>> */
    public function wrappedInItself(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $map       = [$map];

        return $map;
    }

    /** @return array<int, array<string, int>> */
    public function writtenThroughAReferenceToAnElement(string $key): array
    {
        $map         = [];
        $alias       = &$map['x'];
        $alias[$key] = 1;

        return $map;
    }

    public function referenceToAPropertyFromAnElement(string $key): void
    {
        $map             = [];
        $map['x']        = &$this->byName;
        $map['x'][$key]  = 1;
    }

    /** @return array<string, int> */
    public function destructuredElement(string $key): array
    {
        $map             = [];
        $map['x'][$key]  = 1;
        [$element]       = $map;

        return $element;
    }

    /** @return array<string, int> */
    public function destructuredTwoLevelsDown(string $key): array
    {
        $map                  = [];
        $map['x']['y'][$key]  = 1;
        [$first, [$element]]  = $map;

        return $element;
    }

    public function spreadByAnotherLiteral(string $key): void
    {
        $map       = [];
        $map[$key] = 1;
        $copy      = [...$map];
    }

    public function spreadOfALiteralThatGoesNowhere(string $key): void
    {
        $copy = [...[$key => 1]];
    }

    public function byReferenceParameterOfAnArrowFunction(string $key): void
    {
        $write = /** @param array<string, int> $out */ static fn (array &$out) => $out[$key] = 1;
    }
}

final class KillsADeepWrites
{
    /** @return array<int, array<int, array<int, array<int, array<int, array<int, array<int, array<string, int>>>>>>>> */
    public function keyedBelowTheDepthSearched(string $key): array
    {
        $map     = [[[[[[[[[[$key => 1]]]]]]]]]];
        $element = $map[0][0];

        return $element;
    }
}

/** @param array<string, int> $out */
function killsAByReferenceParameterOfAFunction(string $key, array &$out): void
{
    $out[$key] = 1;
}

function killsAWritesASecondGlobal(string $key): void
{
    global $killsAOther, $killsARegistry;

    $killsARegistry[$key] = 1;
}

/** @return array<string, int> */
function killsAReadsASecondGlobal(): array
{
    global $killsAUnused, $killsARegistry;

    return $killsARegistry;
}
