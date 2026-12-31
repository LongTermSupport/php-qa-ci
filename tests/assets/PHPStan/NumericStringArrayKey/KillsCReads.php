<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * A local array written under a string key, then read in a way that does or
 * does not let an int key reach code. Analysed, never run. A method named
 * reads* is reported; one named ignores* is not.
 */
final class KillsCReads
{
    /** @param array<string, int> $map */
    public function __construct(private array $map = [])
    {
    }

    public function readsByASpreadIntoAFunction(string $s): void
    {
        $one     = [];
        $one[$s] = 1;
        $two     = [];
        $two[$s] = 1;
        var_dump(...$one, ...$two);
    }

    public function readsByASpreadIntoAnUnknownCallee(mixed $unknown, string $s): void
    {
        $one     = [];
        $one[$s] = 1;
        $two     = [];
        $two[$s] = 1;
        $unknown->foo(...$one, ...$two);
    }

    public function readsByASpreadAndAGenericFunction(string $s): void
    {
        $one     = [];
        $one[$s] = 1;
        $two     = [];
        $two[$s] = 1;
        killsCEachKey($two, ...$one);
    }

    public function readsEitherOfTwoByAGenericFunction(string $s, bool $c): void
    {
        $one     = [];
        $one[$s] = 1;
        $two     = [];
        $two[$s] = 1;
        killsCEachKey($c ? $one : $two);
    }

    public function readsBothArgumentsOfAGenericFunction(string $s): void
    {
        $one     = [];
        $one[$s] = 1;
        $two     = [];
        $two[$s] = 1;
        killsCTwoMaps($one, $two);
    }

    public function readsALiteralByAGenericFunction(string $s): void
    {
        killsCEachKey([$s => 1]);
    }

    public function readsByAGenericStaticMethod(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        self::eachStatic($map);
    }

    public function readsByAGenericNullsafeMethod(?self $other, string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $other?->eachStatic($map);
    }

    public function readsByAGenericMethodOfAnObjectsStatic(self $other, string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $other::eachStatic($map);
    }

    public function ignoresFunctionsKnownByName(string $s): void
    {
        $map     = [];
        $map[$s] = 'a';
        $flipped = array_column([], 'a');
        $count   = count($map);
        $kept    = array_filter($map);
    }

    public function readsByCountingWhatArrayKeysSpreads(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        count(...array_keys($map));
    }

    public function readsByAnotherFunctionGivenStrval(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        in_array('strval', array_keys($map), true);
    }

    public function readsByAStrvalCallThatIsNotFirstClass(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_map(strval(1), array_keys($map));
    }

    public function readsByAVariableFirstClassCallable(callable $f, string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_map($f(...), array_keys($map));
    }

    public function readsByIntval(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_map('intval', array_keys($map));
    }

    public function ignoresKeysMadeStringsByName(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_map('STRVAL', array_keys($map));
    }

    public function readsByFilteringByKey(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_filter($map, static fn (string $k): bool => true, \ARRAY_FILTER_USE_KEY);
    }

    public function ignoresAnotherFunctionOfThreeArguments(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        in_array($map, [], true);
    }

    public function readsByASortWhoseCallbackTakesKeys(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        uksort($map, static fn (string $a): int => 0);
    }

    public function ignoresANamedCallbackTakingNoKey(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_find(callback: static fn (int $v): bool => true, array: $map);
    }

    public function ignoresANamedCallbackAfterTheArray(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        array_find(array: $map, callback: static fn (int $v): bool => true);
    }

    public function readsByACallbackNamedAsAString(string $s): void
    {
        $map     = [];
        $map[$s] = 'a';
        array_any($map, 'is_int');
    }

    public function readsByAStaticCallDeclaringStringKeys(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        self::takesStatic($map);
    }

    public function readsByANullsafeCall(?self $other, string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $other?->takesMap($map);
    }

    public function ignoresANewStatic(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        new static($map);
    }

    public function ignoresANewOfAVariableClass(string $class, string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        new $class($map);
    }

    public function ignoresANewOfAClassUnknownOrWithoutAConstructor(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        new KillsCNoSuchClass($map);
        new \stdClass($map);
    }

    public function readsByTheFirstNamedParameterGivenLast(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $this->takesTwo(second: 1, first: $map);
    }

    public function readsByAVariadicParameterPastTheFirst(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $this->takesMaps([], $map);
    }

    public function ignoresAnExtraArgumentToANonVariadic(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $this->takesMap([], $map);
    }

    public function ignoresKeysOnlyConcatenated(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        foreach ($map as $k => $v) {
            echo $k . '!';
        }
    }

    public function readsKeysInABodyReadingByAVariableVariable(string $s, string $name): void
    {
        $map     = [];
        $map[$s] = 1;
        foreach ($map as $k => $v) {
            echo $$name;
        }
    }

    public function readsKeysInABodyThatIncludes(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        foreach ($map as $k => $v) {
            include 'x.php';
        }
    }

    public function readsKeysInABodyThatCallsByName(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        foreach ($map as $k => $v) {
            get_defined_vars();
        }
    }

    public function readsTheFirstNamedInLineOrder(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $this->takesMap($map);
        $this->takesMap($map);
    }

    public function readsThroughACopyAfterTwoAlike(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $used    = $map;
        $twice   = $map;
        $twice   = $map;
        $this->takesMap($used);
    }

    public function readsAfterEightLevelsDownAndUp(string $s): void
    {
        $map     = [];
        $map[$s] = 1;
        $held    = [[[[[[[[$map]]]]]]]];
        $back    = $held[0][0][0][0][0][0][0][0];
        $this->takesMap($back);
    }

    public function ignoresAHeldIteratorWhateverAnotherMethodDoesWithItsName(string $dir): void
    {
        $iterator = new \FilesystemIterator($dir);
        foreach (iterator_to_array($iterator) as $name => $file) {
            $this->takesName($name);
        }
    }

    public function readsAHeldIteratorHandedToAnotherFunctionFirst(string $dir): void
    {
        $iterator = new \FilesystemIterator($dir);
        iterator_count($iterator);
        foreach (iterator_to_array($iterator) as $name => $file) {
            $this->takesName($name);
        }
    }

    public function readsAHeldIteratorTakenWithASpreadSecondArgument(string $dir): void
    {
        $iterator = new \FilesystemIterator($dir);
        foreach (iterator_to_array($iterator, ...[false]) as $name => $file) {
            $this->takesName($name);
        }

        iterator_count($iterator);
    }

    /**
     * @template K of array-key
     *
     * @param array<K, mixed> $map
     *
     * @return list<K>
     */
    public static function eachStatic(array $map): array
    {
        return array_keys($map);
    }

    /** @param array<string, int> $map */
    public function takesMap(array $map): void
    {
    }

    /** @param array<string, int> $map */
    private static function takesStatic(array $map): void
    {
    }

    /** @param array<string, int> $first */
    private function takesTwo(array $first, int $second): void
    {
    }

    /** @param array<string, int> ...$maps */
    private function takesMaps(array ...$maps): void
    {
    }

    private function takesName(string $name): void
    {
    }
}

/**
 * @template K of array-key
 *
 * @param array<K, mixed> $map
 *
 * @return list<K>
 */
function killsCEachKey(array $map, mixed ...$rest): array
{
    return array_keys($map);
}

/**
 * @template K of array-key
 * @template J of array-key
 *
 * @param array<K, mixed> $first
 * @param array<J, mixed> $second
 *
 * @return list<J|K>
 */
function killsCTwoMaps(array $first, array $second): array
{
    return [];
}
