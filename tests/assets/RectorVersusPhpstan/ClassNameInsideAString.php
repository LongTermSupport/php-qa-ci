<?php

declare(strict_types=1);

namespace Fixture\RectorVersusPhpstan\ClassNameInsideAString;

/*
 * Clash: Rector StringClassNameToClassConstantRector (php55 set) versus PHPStan class.notFound.
 *
 * From Rector 2.9 the rule also rewrites a class name that sits inside a longer string into
 * `'...' . \The\Name::class . '...'`. Rector resolves the name against whatever it can load,
 * its own bundled classes included, so the class it writes may be one the project cannot
 * load, and PHPStan reports class.notFound.
 */
final class Message
{
    public function text(): string
    {
        return 'Class Rector\Config\RectorConfig not found.';
    }
}
