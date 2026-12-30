<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Support;

use PHPStan\Node\Printer\Printer;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The printer PHPStan's own container supplies, for a test that is not a
 * RuleTestCase: the shipped collectors take it by injection and never build one.
 *
 * @internal
 */
final readonly class PhpstanPrinter
{
    public static function get(): Printer
    {
        return PHPStanTestCase::getContainer()->getByType(Printer::class);
    }
}
