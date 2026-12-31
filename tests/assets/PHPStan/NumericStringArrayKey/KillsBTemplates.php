<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Callees generic in their arguments' keys or values, read from their signatures. */
final class KillsBTemplates
{
    public function aBoundedValueInAList(string $name): void
    {
        $rows             = [];
        $rows[0][$name]   = 1;
        $this->boundedList($rows);
    }

    /** @return array<string, int> */
    public function theSameArrayHandedBack(string $name): array
    {
        $map        = [];
        $map[$name] = 1;

        return $this->identity($map);
    }

    /** @return list<array<string, int>> */
    public function theArrayHandedBackInAList(string $name): array
    {
        $map        = [];
        $map[$name] = 1;

        return $this->wrap($map);
    }

    /** @return array<string, mixed> */
    public function theArrayHandedBackInAListIsNotItself(string $name): array
    {
        $map        = [];
        $map[$name] = 1;
        $wrapped    = $this->wrap($map);

        return $wrapped;
    }

    /** @return array<string, int> */
    public function keysHandedBackOneLevelDownAreNotTheResultsOwn(string $name): array
    {
        $map        = [];
        $map[$name] = 1;
        $nested     = $this->nest($map);

        return $nested;
    }

    /** @return list<array<string, int>> */
    public function keysHandedBackAtTwoDepths(string $name): array
    {
        $map        = [];
        $map[$name] = 1;

        return $this->twice($map);
    }

    public function twoKeyTemplates(string $name): void
    {
        $map             = [];
        $map['a'][$name] = 1;
        $this->twoTemplates($map);
    }

    public function aGapInTheBound(string $name): void
    {
        $map                  = [];
        $map['a'][0][$name]   = 1;
        $this->gapBound($map);
    }

    public function theEighthDepthOfATemplateValue(string $name): void
    {
        $map                                           = [];
        $map['a']['b']['c']['d']['e']['f']['g'][$name] = 1;
        $this->anything($map);
    }

    public function aTemplateBelowTheSearchedDepths(string $name): void
    {
        $map                                 = [];
        $map[0][0][0][0][0][0][0][$name]     = 1;
        $this->deepValue($map);
    }

    public function aKeyReturnedBelowTheSearchedDepths(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->deepKey($map);
    }

    public function aKeyTemplateInTheReturnOnly(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->keyList($map);
    }

    public function aKeyTemplateInAnotherParameter(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->eachKey($map, static function (): void {});
    }

    public function aKeyTemplateInTheOutType(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->keysOut($map);
    }

    public function aKeyTemplateOneLevelDown(string $name): void
    {
        $rows           = [];
        $rows[0][$name] = 1;
        $this->innerKeys($rows);
    }

    /** @return array<string, int> */
    public function aFunctionToldToPreserveKeysThatIsNotOneOfPhps(string $name): array
    {
        $map        = [];
        $map[$name] = 1;
        $other      = $this->zero();
        $other      = killsBUnrelated($map, preserve_keys: true);

        return $other;
    }

    public function preservingByNameOutOfOrder(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->takesMap(array_slice($map, preserve_keys: true, offset: 0));
    }

    public function preservingByNameAheadOfAPosition(string $name): void
    {
        $map        = [];
        $map[$name] = 1;
        $this->takesMap(array_slice(array: $map, preserve_keys: true, offset: 0, length: null));
    }

    /**
     * @template T of array<string, int>
     *
     * @param list<T> $rows
     */
    private function boundedList(array $rows): void
    {
    }

    /**
     * @template T
     *
     * @param T $value
     *
     * @return T
     */
    private function identity(mixed $value): mixed
    {
        return $value;
    }

    /**
     * @template T
     *
     * @param T $value
     *
     * @return list<T>
     */
    private function wrap(mixed $value): array
    {
        return [$value];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int> $map
     *
     * @return array<string, array<K, int>>
     */
    private function nest(array $map): array
    {
        return ['a' => $map];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int> $map
     *
     * @return array<K, array<K, int>>
     */
    private function twice(array $map): array
    {
        return [];
    }

    /**
     * @template K of array-key
     * @template L of array-key
     *
     * @param array<K, array<L, int>> $map
     */
    private function twoTemplates(array $map): void
    {
    }

    /**
     * @template T of array<string, array<int, array<string, int>>>
     *
     * @param T $map
     */
    private function gapBound(array $map): void
    {
    }

    /**
     * @template T
     *
     * @param T $value
     */
    private function anything(mixed $value): void
    {
    }

    /**
     * @template T
     *
     * @param list<list<list<list<list<list<list<array<string, T>>>>>>>> $value
     */
    private function deepValue(array $value): void
    {
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int> $map
     *
     * @return list<list<list<list<list<list<list<list<array<K, int>>>>>>>>>
     */
    private function deepKey(array $map): array
    {
        return [];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int> $map
     *
     * @return list<K>
     */
    private function keyList(array $map): array
    {
        return array_keys($map);
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int>     $map
     * @param callable(K): void $each
     */
    private function eachKey(array $map, callable $each): void
    {
    }

    /**
     * @template K of array-key
     *
     * @param array<K, int> $map
     *
     * @param-out list<K> $map
     */
    private function keysOut(array &$map): void
    {
        $map = array_keys($map);
    }

    /**
     * @template K of array-key
     *
     * @param list<array<K, int>> $rows
     *
     * @return list<K>
     */
    private function innerKeys(array $rows): array
    {
        return [];
    }

    private function zero(): int
    {
        return 0;
    }

    /** @param array<string, int> $map */
    private function takesMap(array $map): void
    {
    }
}

/** @param array<array-key, int> $map */
function killsBUnrelated(array $map, bool $preserve_keys): int
{
    return 0;
}
