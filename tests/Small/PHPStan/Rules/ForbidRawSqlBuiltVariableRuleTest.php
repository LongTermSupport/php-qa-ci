<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidRawSqlBuiltVariableRule;
use LTS\PHPQA\PHPStan\Rules\ForbidRawSqlRule;
use LTS\PHPQA\PHPStan\Rules\RawSqlBuiltVariableCollector;
use LTS\PHPQA\PHPStan\Rules\RawSqlVariableCallCollector;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<ForbidRawSqlBuiltVariableRule>
 *
 * @internal
 */
#[CoversClass(ForbidRawSqlBuiltVariableRule::class)]
#[CoversClass(RawSqlBuiltVariableCollector::class)]
#[CoversClass(RawSqlVariableCallCollector::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ForbidRawSqlRule::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\LTS\PHPQA\PHPStan\Rules\ClassNameVariableWriteCollector::class)]
#[Small]
final class ForbidRawSqlBuiltVariableRuleTest extends RuleTestCase
{
    /** Each flagged line of the fixture: the method it calls, the variable and where that was built. */
    private const array FLAGGED = [
        20 => ['query', 'sql', 19],
        26 => ['prepare', 'interpolated', 25],
        28 => ['exec', 'formatted', 27],
        31 => ['query', 'joined', 29],
        56 => ['exec', 'line', 56],
    ];

    #[Test]
    public function aStatementBuiltInAVariableBeforehandIsFlagged(): void
    {
        $expected = [];
        foreach (self::FLAGGED as $line => [$method, $variable, $builtOn]) {
            $expected[] = [
                \sprintf(
                    'SQL built from strings in $%s (line %d) and passed to %s() is banned (OWASP A03 SQL Injection). '
                    . 'Use parameterised queries with placeholders instead. '
                    . 'See docs/phpstan-rules/forbid-raw-sql.md for safe alternatives.',
                    $variable,
                    $builtOn,
                    $method,
                ),
                $line,
            ];
        }

        $fixture = __DIR__ . '/../../../assets/PHPStan/RawSqlBuiltVariable/RawSqlBuiltVariable.php';
        // ForbidRawSqlRuleTest's DBAL stand-in, loaded before PHPStan can cache the name as
        // unknown for the rest of the test process.
        require_once __DIR__ . '/../../../assets/PHPStan/RawSql/RawSql.php';
        require_once $fixture;

        $this->analyse([$fixture], $expected);
    }

    /** The finding is in the trait's file, whose lines it counts, once however many classes use it. */
    #[Test]
    public function aStatementInATraitIsReportedOnceInTheTrait(): void
    {
        require_once __DIR__ . '/../../../assets/PHPStan/RawSql/RawSql.php';
        $fixture = __DIR__ . '/../../../assets/PHPStan/RawSqlBuiltVariable/RawSqlInTrait.php';
        require_once $fixture;

        $errors = $this->gatherAnalyserErrors([$fixture]);

        self::assertCount(1, $errors);
        self::assertSame(12, $errors[0]->getLine());
        self::assertSame(\Safe\realpath($fixture), \Safe\realpath($errors[0]->getFile()));
    }

    #[Test]
    public function theRuleAndItsCollectorsAreInTheDefaultSet(): void
    {
        $neon = \Safe\file_get_contents(__DIR__ . '/../../../../rules-default.neon');

        self::assertStringContainsString('    - ' . ForbidRawSqlBuiltVariableRule::class . "\n", $neon);
        self::assertStringContainsString('class: ' . RawSqlBuiltVariableCollector::class . "\n", $neon);
        self::assertStringContainsString('class: ' . RawSqlVariableCallCollector::class . "\n", $neon);
        self::assertSame(ForbidRawSqlRule::IDENTIFIER, ForbidRawSqlBuiltVariableRule::IDENTIFIER);
    }

    protected function getRule(): Rule
    {
        return new ForbidRawSqlBuiltVariableRule();
    }

    protected function getCollectors(): array
    {
        return [new RawSqlBuiltVariableCollector(), new RawSqlVariableCallCollector()];
    }
}
