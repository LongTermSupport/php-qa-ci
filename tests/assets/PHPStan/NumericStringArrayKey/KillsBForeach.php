<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Arrays taken apart by foreach. */
final class KillsBForeach
{
    public mixed $held = null;

    /** @return array<string, int> */
    public function aValueByReference(string $name): array
    {
        $rows = [[]];
        foreach ($rows as $index => &$row) {
            $rows[0][$name] = 1;

            return $row;
        }

        return [];
    }

    /** @return list<array<string, int>> */
    public function aWriteThroughAReference(string $name): array
    {
        $rows = [[]];
        foreach ($rows as $index => &$row) {
            $row[$name] = 1;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function aWriteThroughAReferenceIsOneLevelDown(string $name): array
    {
        $rows = [[]];
        foreach ($rows as &$row) {
            $row[$name] = 1;
        }

        return $rows;
    }

    /** @return array<string, int> */
    public function destructuredWithAKey(string $name): array
    {
        $rows              = [];
        $rows[0][0][$name] = 1;
        foreach ($rows as $index => [$inner]) {
            return $inner;
        }

        return [];
    }

    /** @return array<string, int> */
    public function destructuredTwoLevelsDown(string $name): array
    {
        $rows              = [];
        $rows[0][0][$name] = 1;
        foreach ($rows as [$inner]) {
            return $inner;
        }

        return [];
    }

    /** @param array<mixed> $rows */
    public function intoAProperty(array $rows, string $name): void
    {
        $rows[0][$name] = 1;
        /** @var array<string, int> $unused */
        foreach ($rows as $this->held) {
        }
    }

    /** @param array<string, int> $map */
    public function intoVariableVariables(array $map, string $pointer): void
    {
        foreach ($map as $$pointer => $value) {
        }

        foreach ($map as $key => $$pointer) {
        }
    }

    /** @param array<mixed> $map */
    public function intoVariableVariablesUnderADocComment(array $map, string $pointer): void
    {
        /** @var array<string, int> $unused */
        foreach ($map as $$pointer => $value) {
        }

        /** @var array<string, int> $unused */
        foreach ($map as $key => $$pointer) {
        }

        /** @var array<string, int> $unused */
        $$pointer = $map;
    }

    /** @param array<int, array<string, int>> $rows */
    public function whatForeachBoundRestated(array $rows): void
    {
        foreach ($rows as $key => $row) {
        }

        /** @var array<string, int> $row */
        $this->takesMap($row);
        /** @var array<string, int> $key */
        $this->takesMap($key);
    }

    /** @param array<string, array{array<string, int>, array<string, int>}> $rows */
    public function whatForeachDestructuredRestated(array $rows): void
    {
        foreach ($rows as $key => [$first, $second]) {
        }

        /** @var array<string, int> $first */
        $this->takesMap($first);
        /** @var array<string, int> $second */
        $this->takesMap($second);
        /** @var array<string, int> $key */
        $this->takesMap($key);
    }

    /** @param iterable<array<string, int>, int> $rows */
    public function anArrayKeyRestated(iterable $rows): void
    {
        foreach ($rows as $key => $count) {
        }

        /** @var array<string, int> $key */
        $this->takesMap($key);
    }

    /** @param array<string, int> $map */
    private function takesMap(array $map): void
    {
    }
}
