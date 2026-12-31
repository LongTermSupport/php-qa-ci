<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** Inline `@var` on a variable the statement does not bind, restating what was written or not. */
final class KillsAHeld
{
    /** @var array<string, int> */
    public array $property = [];

    /** @param array<string, int> $map */
    public function incrementedElementsStayKnown(array $map): void
    {
        ++$map['a'];
        /** @var array<string, int> $map */
        $this->noop();
    }

    /** @param array<string, int> $map */
    public function decrementedElementsStayKnown(array $map): void
    {
        --$map['a'];
        /** @var array<string, int> $map */
        $this->noop();
    }

    /** @param array<string, int> $map */
    public function postIncrementedElementsStayKnown(array $map): void
    {
        $map['a']++;
        /** @var array<string, int> $map */
        $this->noop();
    }

    /** @param array<string, int> $map */
    public function postDecrementedElementsStayKnown(array $map): void
    {
        $map['a']--;
        /** @var array<string, int> $map */
        $this->noop();
    }

    /** @param array<string, int> $map */
    public function subtractedElementsStayKnown(array $map): void
    {
        $map['a'] -= 1;
        /** @var array<string, int> $map */
        $this->noop();
    }

    /**
     * @param array<string, int>    $typed
     * @param array<array-key, int> $unknown
     */
    public function writtenLaterInAWhileLoop(array $typed, array $unknown, bool $more): void
    {
        $map = $typed;
        while ($more) {
            /** @var array<string, int> $map */
            $this->noop();
            $map = $unknown;
        }
    }

    /**
     * @param array<string, int>    $typed
     * @param array<array-key, int> $unknown
     */
    public function writtenLaterInADoLoop(array $typed, array $unknown, bool $more): void
    {
        $map = $typed;
        do {
            /** @var array<string, int> $map */
            $this->noop();
            $map = $unknown;
        } while ($more);
    }

    /** @param array<array-key, int> $unknown */
    public function assertedOnAWhileLoop(array $unknown, bool $more): void
    {
        $map = $unknown;
        /** @var array<string, int> $map */
        while ($more) {
            $this->noop();
        }
    }

    /**
     * @param array<string, int>    $typed
     * @param array<array-key, int> $unknown
     */
    public function destructuredValuesStayKnown(array $typed, array $unknown): void
    {
        [$first, $second] = [$unknown, $typed];
        /** @var array<string, int> $second */
        $this->noop();
    }

    /**
     * @param array<string, int>    $typed
     * @param array<array-key, int> $unknown
     */
    public function destructuredPastASkippedElement(array $typed, array $unknown): void
    {
        [, $second] = [$unknown, $typed];
        /** @var array<string, int> $second */
        $this->noop();
    }

    /** @param array<string, int> $typed */
    public function nestedDestructuredValuesStayKnown(array $typed): void
    {
        [$a, $b, [$c, $d]] = [$typed, $typed, [$typed, $typed]];
        /** @var array<string, int> $a */
        $this->noop();
        /** @var array<string, int> $b */
        $this->noop();
        /** @var array<string, int> $c */
        $this->noop();
        /** @var array<string, int> $d */
        $this->noop();
    }

    /** @param array<string, int> $typed */
    public function destructuredBeyondTheDepthSearched(array $typed): void
    {
        [[[[[[[[[$deep]]]]]]]]] = [[[[[[[[[$typed]]]]]]]]];
        /** @var array<string, int> $deep */
        $this->noop();
    }

    /** @param array<string, int> $typed */
    public function destructuredIntoWhatIsNotALocalVariable(array $typed, string $name): void
    {
        [$this->property] = [$typed];
        [$$name]          = [$typed];
    }

    public function anEmptyArrayIsKnownAtEveryDepth(): void
    {
        $map = [];
        /** @var array<string, array<string, int>> $map */
        $this->noop();
    }

    /** @param array<string, int> $typed */
    public function nothingIsKnownBelowAValueThatIsNoArray(array $typed): void
    {
        $map = $typed;
        /** @var array<string, array<int, array<string, int>>> $map */
        $this->noop();
    }

    /** @param array<string, array<string, int>> $typed */
    public function bothDepthsStayKnown(array $typed): void
    {
        $map = $typed;
        /** @var array<string, array<string, int>> $map */
        $this->noop();
    }

    private function noop(): void
    {
    }
}
