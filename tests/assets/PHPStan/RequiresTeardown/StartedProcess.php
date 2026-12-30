<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;

/**
 * Fixture: a creator whose constructor starts a process, released by calling stop() on
 * the constructed object.
 *
 * @internal
 */
final class StartedProcess
{
    #[RequiresTeardown('stop')]
    public function __construct()
    {
    }

    public function stop(): void
    {
    }
}
