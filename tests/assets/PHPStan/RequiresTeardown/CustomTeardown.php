<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

use Attribute;

/**
 * Fixture: a project-defined teardown attribute in the project's own namespace. The
 * reader takes the teardown method from its first argument, as it does from the
 * package's reference attribute.
 *
 * @internal
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class CustomTeardown
{
    public function __construct(public string $method)
    {
    }
}
