<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ArrowFunctionSpanCollector;
use LTS\PHPQA\PHPStan\Rules\ForbidNumericStringArrayKeyRule;
use LTS\PHPQA\PHPStan\Rules\NumericStringArrayKeyCollector;
use LTS\PHPQA\PHPStan\Rules\NumericStringArrayKeyWritesCollector;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\FileTypeMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 *
 * @extends RuleTestCase<ForbidNumericStringArrayKeyRule>
 */
#[CoversClass(ForbidNumericStringArrayKeyRule::class)]
#[CoversClass(NumericStringArrayKeyCollector::class)]
#[CoversClass(NumericStringArrayKeyWritesCollector::class)]
#[CoversClass(ArrowFunctionSpanCollector::class)]
#[Medium]
final class NumericStringArrayKeyKillsCTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__ . '/../../../assets/PHPStan/NumericStringArrayKey';

    #[Test]
    public function aForeachKeyTheLoopBodyMayWriteIsNotTakenAsAKeyPhpMade(): void
    {
        require_once self::FIXTURES . '/KillsCRebind.php';

        self::assertSame(
            <<<'FINDINGS'
                21 $this->counts|it is declared array<string, int>
                30 $this->counts|it is declared array<string, int>
                39 $this->counts|it is declared array<string, int>
                48 $this->counts|it is declared array<string, int>
                57 $this->counts|it is declared array<string, int>
                66 $this->counts|it is declared array<string, int>
                75 $this->counts|it is declared array<string, int>
                84 $this->counts|it is declared array<string, int>
                94 $this->counts|it is declared array<string, int>
                104 $this->counts|it is declared array<string, int>
                114 $this->counts|it is declared array<string, int>
                123 $this->counts|it is declared array<string, int>
                132 $this->counts|it is declared array<string, int>
                141 $this->counts|it is declared array<string, int>
                151 $this->counts|it is declared array<string, int>
                160 $this->counts|it is declared array<string, int>
                169 $this->counts|it is declared array<string, int>
                178 $this->counts|it is declared array<string, int>
                187 $this->counts|it is declared array<string, int>
                232 $this->counts|it is declared array<string, int>
                FINDINGS,
            $this->findings('KillsCRebind'),
        );
    }

    #[Test]
    public function anInlineVarIsJudgedByWhatEveryReachingWriteLeavesKnown(): void
    {
        require_once self::FIXTURES . '/KillsCHeld.php';

        self::assertSame(
            <<<'FINDINGS'
                46 $map|line 46 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                87 $map[…]|line 87 asserts it array<array<string, int>> in an inline @var over keys PHPStan does not know
                103 $map|line 103 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                130 $map|line 130 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                148 $map|line 148 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                175 $map|line 175 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                183 $map|line 183 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                193 $map|line 193 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                202 $map|line 202 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                226 $map|line 226 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                234 $map|line 234 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                284 $map|line 284 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                363 $map[…]|line 363 asserts it array<array<string, int>> in an inline @var over keys PHPStan does not know
                FINDINGS,
            $this->findings('KillsCHeld'),
        );
    }

    #[Test]
    public function keysAreReportedOnlyWhereTheyMayReachCodeAsInts(): void
    {
        require_once self::FIXTURES . '/KillsCReads.php';

        self::assertSame(
            <<<'FINDINGS'
                22 $one|line 25 spreads it
                24 $two|line 25 spreads it
                31 $one|line 34 spreads it
                33 $two|line 34 spreads it
                40 $one|line 43 spreads it
                42 $two|line 43 reads its keys with killsCEachKey()
                49 $one|line 52 reads its keys with killsCEachKey()
                51 $two|line 52 reads its keys with killsCEachKey()
                58 $one|line 61 reads its keys with killsCTwoMaps()
                60 $two|line 61 reads its keys with killsCTwoMaps()
                66 The array literal|line 66 reads its keys with killsCEachKey()
                72 $map|line 73 reads its keys with eachStatic()
                79 $map|line 80 reads its keys with eachStatic()
                102 $map|line 103 reads its keys with array_keys()
                109 $map|line 110 reads its keys with array_keys()
                116 $map|line 117 reads its keys with array_keys()
                123 $map|line 124 reads its keys with array_keys()
                130 $map|line 131 reads its keys with array_keys()
                144 $map|line 145 reads its keys with array_filter()
                158 $map|line 159 reads its keys with uksort()
                179 $map|line 180 reads its keys with array_any()
                186 $map|line 187 passes it to takesStatic() as array<string, int>
                193 $map|line 194 passes it to takesMap() as array<string, int>
                222 $map|line 223 passes it to takesTwo() as array<string, int>
                229 $map|line 230 passes it to takesMaps() as array<string, int>
                252 $map|line 253 reads its keys with foreach
                261 $map|line 262 reads its keys with foreach
                270 $map|line 271 reads its keys with foreach
                279 $map|line 280 passes it to takesMap() as array<string, int>
                287 $map|line 291 passes it to takesMap() as array<string, int>
                297 $map|line 300 passes it to takesMap() as array<string, int>
                315 The result of iterator_to_array()|line 315 reads its keys with foreach
                323 The result of iterator_to_array()|line 323 reads its keys with foreach
                FINDINGS,
            $this->findings('KillsCReads'),
        );
    }

    #[Test]
    public function aForeachInAnotherFileDoesNotBindAGlobalKey(): void
    {
        require_once self::FIXTURES . '/KillsCGlobalWrite.php';
        require_once self::FIXTURES . '/KillsCGlobalLoop.php';

        self::assertSame(
            <<<'FINDINGS'
                17 $map|line 18 passes it to killsCTakesMap() as array<string, int>
                FINDINGS,
            $this->findings('KillsCGlobalWrite', 'KillsCGlobalLoop'),
        );
    }

    #[Test]
    public function aContinueThatLeavesASwitchKeepsTheEarlierWrite(): void
    {
        self::assertSame(
            <<<'FINDINGS'
                28 $map|line 28 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                FINDINGS,
            $this->findings('KillsCContinue'),
        );
    }

    protected function getRule(): Rule
    {
        return new ForbidNumericStringArrayKeyRule();
    }

    protected function getCollectors(): array
    {
        return [new NumericStringArrayKeyCollector(self::createReflectionProvider(), self::getContainer()->getByType(FileTypeMapper::class)), new NumericStringArrayKeyWritesCollector(), new ArrowFunctionSpanCollector()];
    }

    /** Each finding of the fixtures as "line target|reason", one to a line, without the text every message shares. */
    private function findings(string ...$fixtures): string
    {
        $errors = $this->gatherAnalyserErrors(array_values(array_map(static fn (string $fixture): string => self::FIXTURES . '/' . $fixture . '.php', $fixtures)));

        return implode("\n", array_map(
            static fn (Error $error): string => $error->getLine() . ' ' . str_replace(
                [' is keyed by a string that may be all digits, which PHP stores as an int key, but ', '. Declare its keys array-key and cast a key to string where one is read, or key it by a value that cannot be all digits. See docs/phpstan-rules/forbid-numeric-string-array-key.md.'],
                ['|', ''],
                $error->getMessage(),
            ),
            $errors,
        ));
    }
}
