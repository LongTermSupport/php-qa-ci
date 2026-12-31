<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidRawSqlRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<ForbidRawSqlRule>
 *
 * @internal
 */
#[CoversClass(ForbidRawSqlRule::class)]
#[Small]
final class ForbidRawSqlRuleTest extends RuleTestCase
{
    /** The method each flagged line of the fixture calls. */
    private const array FLAGGED = [
        36 => 'prepare',
        37 => 'query',
        38 => 'exec',
        39 => 'query',
        40 => 'query',
        41 => 'prepare',
        42 => 'real_query',
        43 => 'multi_query',
        44 => 'execute_query',
        45 => 'executeQuery',
        46 => 'ExecuteStatement',
        47 => 'prepare',
        48 => 'query',
        49 => 'prepare',
        50 => 'query',
        51 => 'executeQuery',
        52 => 'fetchOne',
        53 => 'query',
        54 => 'query',
        55 => 'query',
        56 => 'query',
        57 => 'executeQuery',
        58 => 'prepare',
        59 => 'query',
        60 => 'query',
        61 => 'prepare',
        62 => 'query',
        63 => 'query',
    ];

    #[Test]
    public function onlyADatabaseReceiverIsFlagged(): void
    {
        $expected = [];
        foreach (self::FLAGGED as $line => $method) {
            $expected[] = [
                \sprintf(
                    'SQL built from strings in %s() argument is banned (OWASP A03 SQL Injection). '
                    . 'Use parameterised queries with placeholders instead. '
                    . 'See docs/phpstan-rules/forbid-raw-sql.md for safe alternatives.',
                    $method,
                ),
                $line,
            ];
        }

        // Loaded first so the reflection provider knows its classes, as a project's autoloaded ones are.
        $fixture = __DIR__ . '/../../../assets/PHPStan/RawSql/RawSql.php';
        require_once $fixture;

        $this->analyse([$fixture], $expected);
    }

    /** The set every consumer gets, so no opting in stands between them and the rule. */
    #[Test]
    public function theRuleIsInTheDefaultSetAndNoOther(): void
    {
        $root = __DIR__ . '/../../../..';
        $line = '    - ' . ForbidRawSqlRule::class . "\n";

        self::assertStringContainsString($line, \Safe\file_get_contents($root . '/rules-default.neon'));
        self::assertStringNotContainsString($line, \Safe\file_get_contents($root . '/rules-optional-symfony.neon'));
    }

    protected function getRule(): Rule
    {
        return new ForbidRawSqlRule();
    }
}
