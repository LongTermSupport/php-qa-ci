<?php

/** @var array<string, int> $map */
declare(strict_types=1);

/** @var array<string, int> $map */
namespace LTS\PHPQA\Tests\Assets\PHPStan\NumericStringArrayKey;

/** @var array<string, int> $map */
use ArrayObject;
/** @var array<string, int> $map */
use LTS\PHPQA\PHPStan\Rules\{ArrowFunctionSpanCollector, NumericStringArrayKeyCollector};

/** @var array<string, int> $map */
const KILLS_A_LIMIT = 1;

/** @var array<string, int> $map */
trait KillsADeclarationsTrait
{
}

final class KillsADeclarations
{
    /** @var array<string, int> $map */
    public const int LIMIT = 1;

    /** @var array<string, int> $map */
    public array $held = [];
}
