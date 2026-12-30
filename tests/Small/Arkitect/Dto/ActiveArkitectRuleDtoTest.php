<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect\Dto;

use LTS\PHPQA\Arkitect\Dto\ActiveArkitectRuleDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** @internal */
#[CoversClass(ActiveArkitectRuleDto::class)]
#[Small]
final class ActiveArkitectRuleDtoTest extends TestCase
{
    #[Test]
    public function aRuleWithNoIdentifierKeepsItsClauseAndExpressions(): void
    {
        $reason = 'a reason';
        $rule   = new ActiveArkitectRuleDto(null, $reason, $reason, null, ['IsEnum'], ['IsFinal']);

        self::assertNull($rule->identifier);
        self::assertSame($reason, $rule->because);
        self::assertSame(['IsEnum'], $rule->that);
        self::assertSame(['IsFinal'], $rule->should);
    }
}
