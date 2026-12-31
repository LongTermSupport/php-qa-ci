<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Writes into targets of every shape, and arrays handed on to declared places. */
final class KillsBTargets
{
    /** @var array<string, int> */
    public array $byName = [];

    /** @var array<int, array<int, array<int, array<int, array<int, array<int, array<int, array<int, array<string, int>>>>>>>>> */
    public array $ninth = [];

    /** @var array<string, int>|false */
    public array|false $orFalse = false;

    /** @var array<string, int> */
    public static array $shared = [];

    public function aVariableVariableKey(string $held): void
    {
        $pointer                = 'held';
        $map                    = [];
        $map[$$pointer]         = 1;
        $this->byName[$$pointer] = 1;
    }

    public function anUndeclaredProperty(string $name): void
    {
        $this->nowhere[$name] = 1;
        self::$nothing[$name] = 1;
    }

    public function aDynamicStaticProperty(string $name, string $property): void
    {
        self::$$property[$name] = 1;
    }

    public function aPropertyOfAVariableVariable(string $name): void
    {
        $holder                  = new self();
        $pointer                 = 'holder';
        $$pointer->byName[$name] = 1;
    }

    public function beyondTheSearchedDepths(string $name): void
    {
        $this->ninth[0][0][0][0][0][0][0][0][$name] = 1;
    }

    public function aPropertyThatMayBeNoArray(string $name): void
    {
        $this->orFalse[$name] = 1;
    }

    /** @return array<string, int> */
    public function bothBranches(string $name, bool $c): array
    {
        $first         = [];
        $first[$name]  = 1;
        $second        = [];
        $second[$name] = 1;
        $either        = $c ? $first : $second;

        return $either;
    }

    /** @return array<string, int> */
    public function bothKeptArguments(string $name): array
    {
        $first         = [];
        $first[$name]  = 1;
        $second        = [];
        $second[$name] = 1;
        $merged        = array_replace($first, $second);

        return $merged;
    }

    /** @return list<array<string, int>> */
    public function bothItemsOfALiteral(string $name): array
    {
        $first         = [];
        $first[$name]  = 1;
        $second        = [];
        $second[$name] = 1;

        return [$first, $second];
    }

    /** @return array<string, int> */
    public function bothBranchesReturned(string $name, bool $c): array
    {
        $first         = [];
        $first[$name]  = 1;
        $second        = [];
        $second[$name] = 1;

        return $c ? $first : $second;
    }

    /** @return array<string, int> */
    public function bothKeysOfALiteral(string $name, string $other): array
    {
        return [$name => 1, $other => 2];
    }

    /**
     * @param list<array<array-key, int>> $rows
     *
     * @return array<string, mixed>
     */
    public function anElementHeldInAReturnedLiteral(array $rows, string $name): array
    {
        $rows[$name] = [];
        $map         = $rows[0];

        return [$map];
    }

    public function namedGlobals(string $name): void
    {
        global $killsBFirst, $killsBSecond;
        $killsBFirst[$name]  = 1;
        $killsBSecond[$name] = 1;
    }

    public function aVariableGlobal(string $pointer): void
    {
        global $$pointer;
    }

    /** @return array<string, int> */
    public function readingTheFirstGlobal(): array
    {
        global $killsBFirst;

        return $killsBFirst;
    }

    /** @return array<string, int> */
    public function readingTheSecondGlobal(): array
    {
        global $killsBSecond;

        return $killsBSecond;
    }

    /**
     * @param array<string, int>    $narrowed
     * @param array<array-key, int> $widened
     *
     * @param-out array<array-key, int> $narrowed
     * @param-out array<string, int>    $widened
     */
    public function outTypes(string $name, array &$narrowed, array &$widened): void
    {
        $narrowed[$name] = 1;
        $widened[$name]  = 1;
    }

    /**
     * @param array<string, int> $first
     * @param array<string, int> $second
     * @param array<string, int> $third
     */
    public function byReferenceParameters(string $name, array &$first, array &$second, array &$third): void
    {
        $first[$name]  = 1;
        $second[$name] = 1;
        $third[$name]  = 1;
    }
}

/** @param array<string, int> $map */
function killsBByReference(string $name, array &$map): void
{
    $map[$name] = 1;
}
