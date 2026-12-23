<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Attribute;

use Attribute;
use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 */
#[CoversClass(RequiresTeardown::class)]
#[Small]
final class RequiresTeardownTest extends TestCase
{
    public function testItExposesTheTeardownMethod(): void
    {
        self::assertSame('drop', new RequiresTeardown('drop')->method);
    }

    public function testItTargetsMethodsOnly(): void
    {
        $attributes = new ReflectionClass(RequiresTeardown::class)->getAttributes(Attribute::class);

        self::assertCount(1, $attributes);
        self::assertSame(Attribute::TARGET_METHOD, $attributes[0]->newInstance()->flags);
    }
}
