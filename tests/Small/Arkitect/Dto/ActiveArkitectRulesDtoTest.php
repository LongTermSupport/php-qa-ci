<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect\Dto;

use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRulesDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** @internal */
#[CoversClass(ActiveArkitectRulesDto::class)]
#[Small]
final class ActiveArkitectRulesDtoTest extends TestCase
{
    #[Test]
    public function byDefaultNoConfigWasReadAndNothingIsListed(): void
    {
        $rules = new ActiveArkitectRulesDto();

        self::assertNull($rules->configPath);
        self::assertNull($rules->note);
        self::assertSame([], $rules->rules);
    }
}
