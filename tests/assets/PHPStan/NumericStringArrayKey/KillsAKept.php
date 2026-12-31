<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

use ArrayObject;

/** Arrays handed through calls, operators and objects that keep, or do not keep, their keys. */
final class KillsAKept
{
    /** @return array<string, int> */
    public function eitherOfTwoLiterals(string $a, string $b, bool $first): array
    {
        return $first ? [$a => 1] : [$b => 2];
    }

    /** @return array<string, int> */
    public function twoLiteralsReplaced(string $a, string $b): array
    {
        return array_replace([$a => 1], [$b => 2]);
    }

    /** @return array<string, int> */
    public function twoKeysInOneLiteral(string $a, string $b): array
    {
        return [$a => 1, $b => 2];
    }

    /** @return list<array<string, int>> */
    public function chunked(string $key): array
    {
        return array_chunk([$key => 1], 2, true);
    }

    /** @return array<string, int> */
    public function reversedKeepingKeys(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_reverse($map, true);
    }

    /** @return array<string, int> */
    public function coalesceAssigned(string $key): array
    {
        $map = null;

        return $map ??= [$key => 1];
    }

    /** @return array<string, int> */
    public function plusAssigned(string $key): array
    {
        $map = [];

        return $map += [$key => 1];
    }

    /** @return array<string, int> */
    public function assigned(string $key): array
    {
        return $map = [$key => 1];
    }

    /** @return array<string, int> */
    public function silenced(string $key): array
    {
        return @[$key => 1];
    }

    /** @return array<string, int> */
    public function assignedByReference(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return $copy = &$map;
    }

    /** @return array<string, int> */
    public function theAssignedSideOfACoalesceAssign(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return $map ??= [];
    }

    /** @return array<string, int> */
    public function handedBackByAnArrayObject(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $object    = new ArrayObject($map);

        return $object->getArrayCopy();
    }

    /** @return array<string, int> */
    public function handedBackNullsafe(string $key, bool $make): array
    {
        $map       = [];
        $map[$key] = 1;
        $object    = $make ? new ArrayObject($map) : null;

        return $object?->getArrayCopy() ?? [];
    }

    /** @return array<string, int> */
    public function madeWithASpreadAfterTheArray(string $key, int ...$rest): array
    {
        $map       = [];
        $map[$key] = 1;
        $object    = new ArrayObject($map, ...$rest);

        return $object->getArrayCopy();
    }

    /** @return array<string, int> */
    public function otherWaysToCallAnObject(string $key, string $method): array
    {
        $map       = [];
        $map[$key] = 1;
        $object    = new ArrayObject($map);
        $counted   = $object->count();
        $dynamic   = $object->$method();
        $static    = self::getArrayCopy();
        $empty     = new ArrayObject();

        return [];
    }

    /** @return array<string, int> */
    public function aCopyOfSomethingThatHoldsNoArray(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $holder    = new KillsAHolder($map);

        return $holder->getArrayCopy();
    }

    /** @return array<string, int> */
    public function heldByAClassThatKeepsNothing(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $holder    = new KillsAHolder($map);

        return $holder;
    }

    /** @return array<string, int> */
    public function mappedOverTwoArrays(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_map(null, $map, [1]);
    }

    /** @return array<int, array<string, int>> */
    public function mappedOverASpread(string $key, callable $callback): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_map($callback, ...[$map]);
    }

    /** @return array<string, int> */
    public function handedBackByAGenericFunction(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return killsAKeeps($map);
    }

    /**
     * @param array<array-key, int> $other
     *
     * @return array<string, int>
     */
    public function onlyTheArgumentsWhoseKeysAreKept(string $key, array $other): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_diff($other, $map);
    }

    /**
     * @param array<array-key, int> $other
     *
     * @return array<string, int>
     */
    public function aLiteralThatIsNotSpread(string $key, array $other): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_diff($other, [$map]);
    }

    /** @return array<string, int> */
    public function aSpreadWhereOnlyOnePositionIsKept(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_diff(...[$map]);
    }

    /** @return array<string, int> */
    public function theArrayNamed(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return array_filter(callback: null, array: $map);
    }

    /** @return array<string, int> */
    public function madeByAClassThatIsNotNamed(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $class     = KillsAHolder::class;
        $first     = new $class($map);
        $second    = new class($map) {
            /** @param array<array-key, int> $held */
            public function __construct(public array $held)
            {
            }
        };
        $third     = new KillsAUnknown($map);
        $fourth    = killsAUnknown($map);

        return $first;
    }

    /** @return array<string, int> */
    public function returnedFromAnObjectOfNoName(string $key): array
    {
        $map       = [];
        $map[$key] = 1;
        $second    = new class($map) {
            /** @param array<array-key, int> $held */
            public function __construct(public array $held)
            {
            }
        };

        return $second;
    }

    public function twoStringTemplates(string $key): void
    {
        killsATakesTwo([$key => [$key => 1]]);
    }

    public function threeStringTemplates(string $key): void
    {
        killsATakesThree([$key => [$key => [$key => 1]]]);
    }

    public function aKeyTemplateAndAValueTemplate(string $key): void
    {
        killsATakesAValue([$key => [$key => [$key => [$key => 1]]]]);
    }

    /** @return array<string, int> */
    public function handedBackFromOneLevelDown(string $key): array
    {
        $groups          = [];
        $groups[0][$key] = 1;

        return killsAFirstGroup($groups);
    }

    /** @param array<array-key, int> $unused */
    public function readByAGenericFunction(string $key, array $unused): void
    {
        $map       = [];
        $map[$key] = 1;
        killsAListsKeys($map);
    }

    /** @return array<string, int> */
    public function namedAfterASpread(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return killsAKeepsSecond(...[1], map: $map);
    }

    /** @param array<array-key, int> $other */
    public function functionsKnownByName(string $key, array $other): void
    {
        $map       = [];
        $map[$key] = 1;
        $a         = count($map);
        $b         = sizeof($map);
        $c         = array_search(1, $map, true);
        $d         = array_key_first([$key => 1]);
        $e         = array_keys([$key => 1]);
        $f         = array_flip([$key => 'a']);
        $g         = array_diff_key([$key => 1], $other);
        $h         = array_intersect_key($other, [$key => 1]);
        $i         = array_slice([$key => 1], 0);
        $j         = array_reverse([$key => 1]);
        $k         = array_map(null, [$key => 1]);
        $l         = array_filter([$key => 1]);
        $m         = array_combine([$key => 'a'], [1]);
        $n         = array_fill_keys([$key => 'a'], 1);
        $o         = array_count_values([$key => 'a']);
        $p         = array_column([[$key => 1]], 'a');
        $q         = array_replace([$key => 1], $other);
        $r         = array_merge([$key => 1], $other);
        $s         = array_chunk([$key => 1], 1);
        $t         = json_encode([$key => 1]);
        $u         = array_unique([$key => 1]);
    }

    public function firstClassCallables(): void
    {
        $filter = array_filter(...);
        $length = strlen(...);
    }

    public static function getArrayCopy(): int
    {
        return 1;
    }

    /** @return array<string, int> */
    public function iteratorToArrayOverAnArray(string $key): array
    {
        $map       = [];
        $map[$key] = 1;

        return iterator_to_array($map);
    }

    /** @return array<string, int> */
    public function iteratorToArrayOverAnotherIterator(): array
    {
        return iterator_to_array(new KillsAKeyed());
    }

    /** @return array<string, int> */
    public function iteratorToArrayOverASpreadIterator(): array
    {
        $arguments = new \FilesystemIterator(__DIR__);

        return iterator_to_array(...$arguments);
    }

    /** @return array<string, int> */
    public function iteratorToArrayOverADynamicName(string $name): array
    {
        return iterator_to_array($$name);
    }

    /** @return array<string, int> */
    public function flippedWhatWasAnIterator(): array
    {
        $names = new \FilesystemIterator(__DIR__);
        /** @var list<string> $names */

        return array_flip($names);
    }
}

final class KillsAHolder
{
    /** @param array<array-key, int> $held */
    public function __construct(private readonly array $held)
    {
    }

    /** @return array<array-key, int> */
    public function getArrayCopy(): array
    {
        return $this->held;
    }
}

/** @implements \IteratorAggregate<string, int> */
final class KillsAKeyed implements \IteratorAggregate
{
    /** @return \Iterator<string, int> */
    public function getIterator(): \Iterator
    {
        yield 'a' => 1;
    }
}

/**
 * @template TKey of array-key
 *
 * @param array<TKey, int> $map
 *
 * @return array<TKey, int>
 */
function killsAKeeps(array $map): array
{
    return $map;
}

/**
 * @template TOuter of string
 * @template TInner of string
 *
 * @param array<TOuter, array<TInner, int>> $map
 */
function killsATakesTwo(array $map): void
{
}

/**
 * @template TOuter of string
 * @template TMiddle of string
 * @template TInner of string
 *
 * @param array<TOuter, array<TMiddle, array<TInner, int>>> $map
 */
function killsATakesThree(array $map): void
{
}

/**
 * @template TOuter of string
 * @template TValue of array<array-key, mixed>
 *
 * @param array<TOuter, TValue> $map
 */
function killsATakesAValue(array $map): void
{
}

/**
 * @template TKey of array-key
 *
 * @param array<int, array<TKey, int>> $groups
 *
 * @return array<TKey, int>
 */
function killsAFirstGroup(array $groups): array
{
    return $groups[0];
}

/**
 * @template TKey of array-key
 *
 * @param array<TKey, int> $map
 *
 * @return list<TKey>
 */
function killsAListsKeys(array $map): array
{
    return array_keys($map);
}

/**
 * @template TKey of array-key
 *
 * @param array<TKey, int> $map
 *
 * @return array<TKey, int>
 */
function killsAKeepsSecond(int $first, array $map): array
{
    return $map;
}
