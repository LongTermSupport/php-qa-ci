<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use ReflectionMethod;

/**
 * Reads the teardown method a creator names in its teardown attribute, through native
 * reflection, so the lookup is unit-tested against real fixture classes apart from
 * PHPStan's Scope.
 *
 * The teardown is the attribute's FIRST argument, positional or the named `method`, read
 * with {@see \ReflectionAttribute::getArguments()}; the attribute is never instantiated.
 * Any attribute with that first argument is recognised, so a project may keep its own in
 * its own namespace rather than depending on the package's reference
 * {@see \LTS\PHPQA\PHPStan\Attribute\RequiresTeardown}.
 */
final readonly class TeardownAttributeReader
{
    private const string NAMED_ARGUMENT = 'method';

    /**
     * @param string $className             the class declaring the creator
     * @param string $methodName            the creator, `__construct` for a `new` expression
     * @param string ...$teardownAttributes attribute FQCNs that mark a creator
     *
     * @return string|null the teardown method as written in the attribute, or null when the
     *                     method does not exist or carries none of the configured attributes
     */
    public function teardownFor(string $className, string $methodName, string ...$teardownAttributes): ?string
    {
        if (!class_exists($className) || !method_exists($className, $methodName)) {
            return null;
        }

        $reflection = new ReflectionMethod($className, $methodName);

        foreach ($teardownAttributes as $teardownAttribute) {
            foreach ($reflection->getAttributes($teardownAttribute) as $attribute) {
                $arguments = $attribute->getArguments();
                $teardown  = $arguments[0] ?? $arguments[self::NAMED_ARGUMENT] ?? null;

                if (\is_string($teardown) && '' !== $teardown) {
                    return $teardown;
                }
            }
        }

        return null;
    }
}
