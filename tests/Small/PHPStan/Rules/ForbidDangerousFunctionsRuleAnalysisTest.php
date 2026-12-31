<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidDangerousFunctionsRule;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * The forms only an analysed file shows: constructs with a node of their own, and a name
 * the parser resolves from an import.
 *
 * @extends RuleTestCase<ForbidDangerousFunctionsRule>
 *
 * @internal
 */
#[CoversClass(ForbidDangerousFunctionsRule::class)]
#[Small]
final class ForbidDangerousFunctionsRuleAnalysisTest extends RuleTestCase
{
    /** Each flagged line of the fixture: how its message starts. */
    private const array FLAGGED = [
        13 => 'eval is banned: executes a string as code',
        14 => 'the backtick operator is banned: runs a shell command',
        15 => 'exec',
    ];

    #[Test]
    public function everyFormOfABannedConstructIsFlagged(): void
    {
        $errors = $this->gatherAnalyserErrors([__DIR__ . '/../../../assets/PHPStan/DangerousForms/DangerousForms.php']);

        self::assertSame(array_keys(self::FLAGGED), array_map(static fn (Error $error): ?int => $error->getLine(), $errors));
        foreach ($errors as $error) {
            self::assertSame(ForbidDangerousFunctionsRule::IDENTIFIER, $error->getIdentifier());
            self::assertStringStartsWith(self::FLAGGED[(int)$error->getLine()], $error->getMessage());
        }
    }

    protected function getRule(): Rule
    {
        return new ForbidDangerousFunctionsRule();
    }
}
