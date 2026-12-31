<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * A long foreach binding a global key, spanning the offset of the write in
 * KillsCGlobalWrite.php. Analysed with it, never run.
 */
function killsCLoopsOverAGlobalKey(array $rows): void
{
    global $killsCKey;
    foreach ($rows as $killsCKey => $row) {
        echo '------------------------------------------------------------------------------------------------';
        echo '------------------------------------------------------------------------------------------------';
        echo '------------------------------------------------------------------------------------------------';
        echo '------------------------------------------------------------------------------------------------';
        echo '------------------------------------------------------------------------------------------------';
        echo '------------------------------------------------------------------------------------------------';
    }
}
