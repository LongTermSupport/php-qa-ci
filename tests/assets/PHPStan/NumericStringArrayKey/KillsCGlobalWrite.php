<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * A write under a global key at an offset which, in KillsCGlobalLoop.php, lies
 * inside a foreach binding that global. Analysed with it, never run.
 */
function killsCWritesUnderAGlobalKey(): void
{
    /** ------------------------------------------------------------------------------------------------ */
    global $killsCKey;
    \assert(\is_string($killsCKey));
    $map             = [];
    $map[$killsCKey] = 1;
    killsCTakesMap($map);
}

/** @param array<string, int> $map */
function killsCTakesMap(array $map): void
{
}
