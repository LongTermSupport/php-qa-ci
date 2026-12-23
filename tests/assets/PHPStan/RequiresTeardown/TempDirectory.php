<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;

/**
 * Fixture: a creator whose teardown is static, called on the creator's own class.
 *
 * @internal
 */
final class TempDirectory
{
    #[RequiresTeardown(method: 'remove')]
    public static function make(): string
    {
        return '/tmp/scratch';
    }

    public static function remove(string $path): void
    {
    }
}
