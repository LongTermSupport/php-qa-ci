<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * An inline @var on a variable already held, after an operation that does or
 * does not leave its keys known to be strings. Analysed, never run. A method
 * named reports* is reported; one named restates* is not.
 */
final class KillsCHeld
{
    /** @var array<string, int> */
    private array $byName = [];

    /** @var array<string, array<string, int>> */
    private array $nested = [];

    /** @var array<int, array<string, int>> */
    private array $lists = [];

    public function restatesAfterPoppingToEmpty(): void
    {
        $map = $this->byName;
        /** @var array{5: int} $map */
        array_pop($map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterShiftingToEmpty(): void
    {
        $map = $this->byName;
        /** @var array{5: int} $map */
        array_shift($map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterPushingOneValue(): void
    {
        $map = $this->byName;
        array_push($map, 1);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterPushingNothing(): void
    {
        $map = $this->byName;
        array_push($map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterWalking(): void
    {
        $map = $this->byName;
        array_walk($map, static fn (int $value, string $key): int => $value);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterPushingAStringKeyedArrayOntoALists(): void
    {
        $map = $this->lists;
        array_push($map, ['a' => 1]);
        /** @var array<array-key, array<string, int>> $map */
        $this->takesNested($map);
    }

    public function restatesAfterPushingASpreadOntoALists(): void
    {
        $map  = $this->lists;
        $more = [['a' => 1]];
        array_push($map, ...$more);
        /** @var array<array-key, array<string, int>> $map */
        $this->takesNested($map);
    }

    public function reportsAfterPushingAnIntKeyedArrayFirst(): void
    {
        $map = $this->nested;
        array_push($map, [5 => 1], ['a' => 1]);
        /** @var array<array-key, array<string, int>> $map */
        $this->takesNested($map);
    }

    public function restatesAfterSplicingNothingIn(): void
    {
        $map = $this->byName;
        array_splice($map, 0, 1, []);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterSplicingAnIntIn(): void
    {
        $map = $this->byName;
        array_splice($map, 0, 1, [1]);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterSplicingOffTheIntKey(): void
    {
        // A literal, whose key order is known; a docblock shape does not state one.
        $map = ['a' => 1, 5 => 2];
        array_splice($map, 1);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterSplicingOutTheIntKeyByLength(): void
    {
        $map = [5 => 2, 'a' => 1];
        array_splice($map, 0, 1);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterSplicingOutTheStringKeyByLength(): void
    {
        $map = $this->byName;
        /** @var array{a: int, 5: int} $map */
        array_splice($map, 0, 1);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterSpreadingByValue(): void
    {
        $map = $this->byName;
        ksort($map);
        $this->takesAny(1, ...$map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterSpreadingIntoAVariadicReference(): void
    {
        $map = $this->byName;
        ksort($map);
        $this->touchAll(1, 2, ...$map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterSpreadingPastTheLastReference(): void
    {
        $map = $this->byName;
        ksort($map);
        $this->touchFirst(1, 2, ...$map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterSpreadingIntoNoParameters(): void
    {
        $map = $this->byName;
        ksort($map);
        $this->takesNone(...$map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterSpreadingIntoAnUnknownCallee(string $unknown): void
    {
        $map = $this->byName;
        ksort($map);
        $unknown(...$map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterANamedArgumentForAnEarlierReference(): void
    {
        $map = $this->byName;
        $this->touchThenTake(second: 1, first: $map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    /** @param list<int> $values */
    public function reportsAfterASpreadFollowedByANamedReference(array $values): void
    {
        $map = $this->byName;
        ksort($map);
        $this->touchThird(1, ...$values, first: $map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsTheSecondOfTwoReferences(): void
    {
        $one = $this->byName;
        $map = $this->byName;
        $this->touchBoth($one, $map);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterAReferenceWrittenBackByAMethodNamedSort(): void
    {
        $array = $this->byName;
        $this->sort($array);
        /** @var array<string, int> $array */
        $this->takesMap($array);
    }

    public function restatesAfterAnElementWithAStringKeyIsWritten(): void
    {
        $map = $this->byName;
        $this->touchAnything($map['a']);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterAnElementWithAnIntKeyIsWritten(): void
    {
        $map = $this->byName;
        $this->touchAnything($map[0]);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsAfterAnAppendedElementIsWritten(): void
    {
        $map = $this->byName;
        $this->touchAnything($map[]);
        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesAfterAnElementIsWrittenAsAStringKeyedArray(): void
    {
        $map = $this->nested;
        $this->fill($map['a']);
        /** @var array<string, array<string, int>> $map */
        $this->takesNested($map);
    }

    /** A default switch whose every case writes, one through a loop that breaks only itself. */
    public function restatesWhenACaseBreaksOnlyItsOwnLoop(string $json, int $c, bool $d): void
    {
        $map = json_decode($json, true);
        switch ($c) {
            case 0:
                while ($d) break;
                $map = $this->byName;
                break;

            default:
                $map = $this->byName;
        }

        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function reportsWhenACaseBreaksOutAfterALoop(string $json, int $c, bool $d): void
    {
        $map = json_decode($json, true);
        switch ($c) {
            case 0:
                if ($d) {
                    while ($d) {
                        $d = false;
                    }

                    break;
                }

                $map = $this->byName;
                break;

            default:
                $map = $this->byName;
        }

        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesWhenAClosureInACaseBreaksItsOwnLoop(string $json, int $c): void
    {
        $map = json_decode($json, true);
        switch ($c) {
            case 0:
                $f = static function (): void {
                    while (true) {
                        break;
                    }
                };
                $map = $this->byName;
                break;

            default:
                $map = $this->byName;
        }

        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesWhenAnEarlierStatementOfABranchWrites(string $json, bool $c): void
    {
        $map = json_decode($json, true);
        if ($c) {
            $map = $this->byName;
            echo 1;
        } else {
            $map = $this->byName;
            echo 2;
        }

        /** @var array<string, int> $map */
        $this->takesMap($map);
    }

    public function restatesBesideAVariableSharingItsNameAsAPrefix(): void
    {
        $map       = $this->byName;
        $mapOfMore = 1;
        /** @var array<string, int> $map */
        $this->takesMap($map);
        echo $mapOfMore;
    }

    public function restatesBeforeAWriteThatFollowsTheLoop(string $json): void
    {
        $map = $this->byName;
        for ($i = 0; $i < 2; ++$i) {
            /** @var array<string, int> $map */
            $this->takesMap($map);
        }

        $map = json_decode($json, true);
    }

    public function restatesOnALoopThatWritesLater(string $json, bool $c): void
    {
        $map = $this->byName;
        /** @var array<string, int> $map */
        while ($c) {
            $map = json_decode($json, true);
        }
    }

    public function restatesOnTheWriteItself(): void
    {
        $map = $this->byName;
        /** @var array<string, int> $map */
        $map[0] = 1;
    }

    public function reportsADepthBelowTheOneKnown(mixed $value): void
    {
        $map = $this->byName;
        /** @var array<array-key, array<string, int>> $map */
        $this->takesNested($map);
    }

    public function restatesInAClosureWithItsOwnWrite(string $json): void
    {
        $map = json_decode($json, true);
        $f   = function (): void {
            $map = $this->byName;
            /** @var array<string, int> $map */
            $this->takesMap($map);
        };
        $f();
    }

    /** @param array<string, int> $map */
    private function takesMap(array $map): void
    {
    }

    /** @param array<array-key, array<string, int>> $map */
    private function takesNested(array $map): void
    {
    }

    private function takesAny(mixed ...$values): void
    {
    }

    private function takesNone(): void
    {
    }

    private function touchAll(mixed &...$values): void
    {
    }

    private function touchFirst(mixed &$first): void
    {
    }

    private function touchThenTake(mixed &$first, mixed $second): void
    {
    }

    private function touchThird(mixed &$first, mixed $second = null, mixed $third = null): void
    {
    }

    private function touchBoth(mixed &$first, mixed &$second): void
    {
    }

    /**
     * @param array<string, int> $array
     */
    private function sort(array &$array): void
    {
    }

    private function touchAnything(mixed &$value): void
    {
    }

    /** @param array<string, int>|null $value */
    private function fill(?array &$value): void
    {
    }
}
