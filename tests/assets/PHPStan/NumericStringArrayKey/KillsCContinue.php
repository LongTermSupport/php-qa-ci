<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/**
 * A `continue` that targets a switch, which leaves it as a break does. PHP
 * warns on compiling it, so this file is analysed and never loaded.
 */
function killsCContinuesPastAWrite(string $json, int $c, bool $d): void
{
    $map = json_decode($json, true);
    switch ($c) {
        case 0:
            if ($d) {
                continue;
            }

            $map = ['fixed' => 1];
            break;

        default:
            $map = ['fixed' => 2];
    }

    /** @var array<string, int> $map */
    echo \count($map);
}
