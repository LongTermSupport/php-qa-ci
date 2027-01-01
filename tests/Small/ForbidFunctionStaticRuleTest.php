<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small;

use LTS\PHPQA\Tests\Support\ForbidFunctionStaticRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 *
 * @extends RuleTestCase<ForbidFunctionStaticRule>
 */
#[CoversNothing]
#[Medium]
final class ForbidFunctionStaticRuleTest extends RuleTestCase
{
    #[Test]
    public function aStaticVariableIsReportedAndAStaticPropertyOrClosureIsNot(): void
    {
        $this->analyse(
            [__DIR__ . '/../assets/PHPStan/FunctionStatic/Fixture.php'],
            [
                [ForbidFunctionStaticRule::MESSAGE, 13],
            ],
        );
    }

    protected function getRule(): Rule
    {
        return new ForbidFunctionStaticRule();
    }
}
