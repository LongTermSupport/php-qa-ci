<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;

/**
 * Fixture: a creator whose static factory acquires a scratch database, released by
 * calling drop() on the object it returns.
 *
 * @internal
 */
final class ScratchDatabase
{
    #[RequiresTeardown('drop')]
    public static function create(): self
    {
        return new self();
    }

    public function query(): void
    {
    }

    public function drop(): void
    {
    }
}
