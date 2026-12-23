<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Attribute;

use Attribute;

/**
 * Marks a creating method as acquiring something that outlives the test unless released:
 * a database, a temp directory, a started process, a booted kernel. `$method` names the
 * teardown that releases it, called on the object the creator returns, or on the creator's
 * own class when that teardown is static. On a constructor, `new X(...)` is the creation.
 *
 * Enforced in test code by {@see \LTS\PHPQA\PHPStan\Rules\RequireTeardownForCreatedResourceRule}
 * (identifier `phpqaci.resourceWithoutTeardown`): every call to an annotated creator is
 * released on every exit, by a finally, a registered shutdown function, or a setUp/tearDown
 * pair. The rule reads the attribute's first argument and never instantiates it, so a
 * project may use an attribute of its own with the same first argument instead.
 *
 * @api consumers annotate their own creating methods with it
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class RequiresTeardown
{
    /**
     * @param string $method the method that releases what the annotated method acquires
     */
    public function __construct(public string $method)
    {
    }
}
