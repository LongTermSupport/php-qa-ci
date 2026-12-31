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
final class NumericStringArrayKeyKillsATest extends RuleTestCase
{
    private const string FIXTURES = __DIR__ . '/../../../assets/PHPStan/NumericStringArrayKey';

    #[Test]
    public function writesOfEveryShapeAreFollowed(): void
    {
        self::assertSame(
            <<<'FINDINGS'
                17 $map|line 19 returns it as array<string, int>
                26 $map|line 28 returns it as array<string, int>
                35 $map|line 37 returns it as array<string, int>
                44 $map|line 46 returns it as array<string, int>
                53 $map|line 55 returns it as array<string, int>
                61 $map[…]|line 63 returns it as array<int, array<string, int>>
                70 $map|line 73 returns it as array<int, array<string, int>>
                81 $alias|line 83 returns it as array<int, array<string, int>>
                90 $map[…]|line 89 makes it a reference to $this->byName, declared array<string, int>
                97 $map[…]|line 100 returns it as array<string, int>
                107 $map[…][…]|line 110 returns it as array<string, int>
                116 $map|line 117 spreads it
                146 $out|line 144 hands it back by reference as array<string, int>
                153 $killsARegistry|line 161 returns it as array<string, int>
                FINDINGS,
            $this->findings('KillsAWrites'),
        );
    }

    #[Test]
    public function anInlineVarIsJudgedOnAVariableTheStatementDoesNotBind(): void
    {
        self::assertSame(
            <<<'FINDINGS'
                62 $map|line 62 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                76 $map|line 76 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                86 $map|line 86 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                132 $deep|line 132 asserts it array<string, int> in an inline @var over keys PHPStan does not know
                154 $map[…][…]|line 154 asserts it array<string, array<int, array<string, int>>> in an inline @var over keys PHPStan does not know
                FINDINGS,
            $this->findings('KillsAHeld'),
        );
    }

    #[Test]
    public function declarationsOfEveryShapeAreRead(): void
    {
        self::assertSame('', $this->findings('KillsADeclarations'));
    }

    #[Test]
    public function keysThroughCallsOperatorsAndObjectsAreReportedWhereRead(): void
    {
        self::assertSame(
            <<<'FINDINGS'
                15 The array literal|line 15 returns it as array<string, int>
                15 The array literal|line 15 returns it as array<string, int>
                21 The array literal|line 21 returns it as array<string, int>
                21 The array literal|line 21 returns it as array<string, int>
                27 The array literal|line 27 returns it as array<string, int>
                27 The array literal|line 27 returns it as array<string, int>
                33 The array literal[…]|line 33 returns it as list<array<string, int>>
                40 $map|line 42 returns it as array<string, int>
                50 $map|line 50 returns it as array<string, int>
                50 The array literal|line 50 returns it as array<string, int>
                58 $map|line 58 returns it as array<string, int>
                58 The array literal|line 58 returns it as array<string, int>
                64 The array literal|line 64 returns it as array<string, int>
                70 The array literal|line 70 returns it as array<string, int>
                77 $map|line 79 returns it as array<string, int>
                86 $map|line 88 returns it as array<string, int>
                95 $map|line 98 returns it as array<string, int>
                105 $map|line 108 returns it as array<string, int>
                115 $map|line 118 returns it as array<string, int>
                177 $map|line 179 returns it as array<string, int>
                221 $map|line 223 returns it as array<string, int>
                279 $groups[…]|line 281 returns it as array<string, int>
                288 $map|line 289 reads its keys with killsAListsKeys()
                296 $map|line 298 returns it as array<string, int>
                305 $map|line 308 reads its keys with array_search()
                309 The array literal|line 309 reads its keys with array_key_first()
                310 The array literal|line 310 reads its keys with array_keys()
                311 The array literal|line 311 reads its keys with array_flip()
                314 The array literal|line 314 reads its keys with array_slice()
                315 The array literal|line 315 reads its keys with array_reverse()
                323 The array literal|line 323 reads its keys with array_merge()
                325 The array literal|line 325 reads its keys with json_encode()
                346 The result of iterator_to_array()|line 346 returns it as array<string, int>
                352 The result of iterator_to_array()|line 352 returns it as array<string, int>
                360 The result of iterator_to_array()|line 360 returns it as array<string, int>
                375 The result of array_flip()|line 375 returns it as array<string, int>
                FINDINGS,
            $this->findings('KillsAKept'),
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

    /** Each finding of the fixture as "line target|reason", one to a line, without the text every message shares. */
    private function findings(string $fixture): string
    {
        $path = self::FIXTURES . '/' . $fixture . '.php';
        require_once $path;

        return implode("\n", array_map(
            static fn (Error $error): string => $error->getLine() . ' ' . str_replace(
                [' is keyed by a string that may be all digits, which PHP stores as an int key, but ', '. Declare its keys array-key and cast a key to string where one is read, or key it by a value that cannot be all digits. See docs/phpstan-rules/forbid-numeric-string-array-key.md.'],
                ['|', ''],
                $error->getMessage(),
            ),
            $this->gatherAnalyserErrors([$path]),
        ));
    }
}
