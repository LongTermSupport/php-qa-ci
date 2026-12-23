<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: a creator marked with a project-defined attribute, and a method with no
 * attribute at all.
 *
 * @internal
 */
final class BootedKernel
{
    #[CustomTeardown('shutdown')]
    public static function boot(): self
    {
        return new self();
    }

    public static function plain(): self
    {
        return new self();
    }

    public function shutdown(): void
    {
    }
}
