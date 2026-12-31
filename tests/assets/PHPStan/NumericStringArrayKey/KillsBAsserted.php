<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Inline @var tags, on every kind of statement that binds a variable or does not. */
final class KillsBAsserted
{
    /** @var array<string, int> */
    private array $byName = [];

    private mixed $held = null;

    public function anUnnamedTagOnAnAssignment(string $json): void
    {
        /** @var array<string, int> */
        $map = json_decode($json, true);
    }

    public function anUnnamedTagOnAnAssignmentOperator(string $json): void
    {
        $map = json_decode($json, true);
        /** @var array<string, int> */
        $map .= 'x';
    }

    public function anUnnamedTagOnAnAssignmentThatIsReturned(string $json): mixed
    {
        /** @var array<string, int> */
        return $map = json_decode($json, true);
    }

    public function anUnnamedTagOnAVariableVariable(string $json, string $pointer): void
    {
        /** @var array<string, int> */
        $$pointer = json_decode($json, true);
    }

    public function aTagForThisBeforeOneForAVariable(string $json): void
    {
        /**
         * @var array<string, int> $this
         * @var array<string, int> $map
         */
        $map = json_decode($json, true);
    }

    public function twoNamedTags(string $json): void
    {
        /**
         * @var array<string, int> $first
         * @var array<string, int> $second
         */
        [$first, $second] = json_decode($json, true);
    }

    public function destructuredOverAKnownVariable(string $json): void
    {
        $map = $this->byName;
        /** @var array<string, int> $map */
        [$map] = json_decode($json, true);
    }

    public function aForeachKeyOverAKnownVariable(string $json): void
    {
        $map = $this->byName;
        /** @var array<string, int> $map */
        foreach (json_decode($json, true) as $map => $value) {
        }
    }

    public function aForeachValueDestructuredOverAKnownVariable(string $json): void
    {
        $map = $this->byName;
        /** @var array<string, int> $map */
        foreach (json_decode($json, true) as [$map]) {
        }
    }

    public function statics(): void
    {
        /**
         * @var array<string, int> $first
         * @var array<string, int> $second
         */
        static $first = [], $second = [];
    }

    public function aStaticWithNoDefault(): void
    {
        /** @var array<string, int> $bare */
        static $bare;
    }

    /** @param array<string, mixed> $decoded */
    public function theSecondDepthOnly(array $decoded): void
    {
        /** @var array<string, array<string, int>> $map */
        $map = $decoded;
    }

    public function aDepthBelowTheFirst(string $json): void
    {
        /** @var list<array<string, int>> $map */
        $map = json_decode($json, true);
    }

    public function twoDepths(string $json): void
    {
        /** @var array<string, array<string, int>> $map */
        $map = json_decode($json, true);
    }

    public function aNullableTag(string $json): void
    {
        /** @var list<array<string, int>|null> $map */
        $map = json_decode($json, true);
    }

    /** @param list<array<string, int>> $rows */
    public function aHeldListRestated(array $rows): void
    {
        $map = $rows;
        /** @var list<array<string, int>> $map */
        $this->takes($map);
    }

    private function takes(mixed $value): void
    {
    }
}
