<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ArrowFunctionSpanCollector;
use LTS\PHPQA\PHPStan\Rules\ForbidNumericStringArrayKeyRule;
use LTS\PHPQA\PHPStan\Rules\NumericStringArrayKeyCollector;
use LTS\PHPQA\PHPStan\Rules\NumericStringArrayKeyWritesCollector;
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
final class NumericStringArrayKeyKillsBTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__ . '/../../../assets/PHPStan/NumericStringArrayKey/';

    private const string T_ROWS = '$rows[…]';

    private const string R_RETURNS_IT_AS_ARRAY_STRING_INT = 'returns it as array<string, int>';

    private const string T_MAP = '$map';

    private const string R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT = 'returns it as list<array<string, int>>';

    private const string T_FIRST = '$first';

    private const string T_SECOND = '$second';

    private const string R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI = 'hands it back by reference as array<string, int>';

    private const string R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE = 'asserts it array<string, int> in an inline @var over keys PHPStan does not know';

    private const string T_UNUSED = '$unused';

    private const string R_ASSERTS_IT_ARRAY_STRING_ARRAY_STRING_INT = 'asserts it array<string, array<string, int>> in an inline @var over keys PHPStan does not know';

    private const string T_MAP_2 = '$map[…]';

    #[Test]
    public function calleesGenericInKeysOrValuesAreReadFromTheirSignatures(): void
    {
        $this->analyseFixture('KillsBTemplates.php', [
                [$this->message(self::T_ROWS, $this->at(14, 'passes it to boundedList() as list<array<string, int>>')), 13],
                [$this->message(self::T_MAP, $this->at(23, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 21],
                [$this->message(self::T_MAP, $this->at(32, self::R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT)), 30],
                [$this->message(self::T_MAP, $this->at(61, self::R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT)), 59],
                [$this->message('$map[…][…]', $this->at(75, 'passes it to gapBound() as array<string, array<int, array<string, int>>>')), 74],
                [$this->message('$map[…][…][…][…][…][…][…]', $this->at(89, 'passes it to deepValue() as list<list<list<list<list<list<list<array<string, int>>>>>>>>')), 88],
                [$this->message(self::T_MAP, $this->at(96, 'reads its keys with deepKey()')), 95],
                [$this->message(self::T_MAP, $this->at(103, 'reads its keys with keyList()')), 102],
                [$this->message(self::T_MAP, $this->at(110, 'reads its keys with eachKey()')), 109],
                [$this->message(self::T_MAP, $this->at(117, 'reads its keys with keysOut()')), 116],
                [$this->message(self::T_ROWS, $this->at(124, 'reads its keys with innerKeys()')), 123],
                [$this->message(self::T_MAP, $this->at(142, 'passes it to takesMap() as array<string, int>')), 141],
                [$this->message(self::T_MAP, $this->at(149, 'passes it to takesMap() as array<string, int>')), 148],
            ]);
    }

    #[Test]
    public function targetsOfEveryShapeAreJudgedByWhatTheyDeclare(): void
    {
        $this->analyseFixture('KillsBTargets.php', [
                [$this->message('$this->byName', 'it is declared array<string, int>'), 27],
                [$this->message('…->byName', 'it is declared array<string, int>'), 45],
                [$this->message(self::T_FIRST, $this->at(67, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 62],
                [$this->message(self::T_SECOND, $this->at(67, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 64],
                [$this->message(self::T_FIRST, $this->at(79, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 74],
                [$this->message(self::T_SECOND, $this->at(79, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 76],
                [$this->message(self::T_FIRST, $this->at(90, self::R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT)), 86],
                [$this->message(self::T_SECOND, $this->at(90, self::R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT)), 88],
                [$this->message(self::T_FIRST, $this->at(101, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 97],
                [$this->message(self::T_SECOND, $this->at(101, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 99],
                [$this->message('The array literal', $this->at(107, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 107],
                [$this->message('The array literal', $this->at(107, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 107],
                [$this->message('$killsBFirst', $this->at(140, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 126],
                [$this->message('$killsBSecond', $this->at(148, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 127],
                [$this->message('$widened', $this->at(158, self::R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI)), 161],
                [$this->message(self::T_FIRST, $this->at(169, self::R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI)), 171],
                [$this->message(self::T_SECOND, $this->at(169, self::R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI)), 172],
                [$this->message('$third', $this->at(169, self::R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI)), 173],
                [$this->message(self::T_MAP, $this->at(178, self::R_HANDS_IT_BACK_BY_REFERENCE_AS_ARRAY_STRI)), 180],
            ]);
    }

    #[Test]
    public function arraysTakenApartByForeachAreFollowed(): void
    {
        $this->analyseFixture('KillsBForeach.php', [
                [$this->message(self::T_ROWS, $this->at(19, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 17],
                [$this->message('$row', $this->at(33, self::R_RETURNS_IT_AS_LIST_ARRAY_STRING_INT)), 30],
                [$this->message('$rows[…][…]', $this->at(53, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 51],
                [$this->message('$rows[…][…]', $this->at(65, self::R_RETURNS_IT_AS_ARRAY_STRING_INT)), 63],
                [$this->message(self::T_UNUSED, $this->at(76, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 76],
                [$this->message(self::T_UNUSED, $this->at(94, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 94],
                [$this->message(self::T_UNUSED, $this->at(98, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 98],
                [$this->message(self::T_UNUSED, $this->at(102, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 102],
                [$this->message('$key', $this->at(114, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 114],
                [$this->message('$key', $this->at(128, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 128],
            ]);
    }

    #[Test]
    public function anInlineVarIsJudgedOnEveryStatementThatBindsOrDoesNot(): void
    {
        $this->analyseFixture('KillsBAsserted.php', [
                [$this->message(self::T_MAP, $this->at(18, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 18],
                [$this->message(self::T_MAP, $this->at(46, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 46],
                [$this->message(self::T_FIRST, $this->at(55, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 55],
                [$this->message(self::T_SECOND, $this->at(55, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 55],
                [$this->message(self::T_MAP, $this->at(62, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 62],
                [$this->message(self::T_MAP, $this->at(69, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 69],
                [$this->message(self::T_MAP, $this->at(77, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 77],
                [$this->message('$bare', $this->at(93, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 93],
                [$this->message(self::T_MAP_2, $this->at(100, self::R_ASSERTS_IT_ARRAY_STRING_ARRAY_STRING_INT)), 100],
                [$this->message(self::T_MAP_2, $this->at(106, 'asserts it list<array<string, int>> in an inline @var over keys PHPStan does not know')), 106],
                [$this->message(self::T_MAP, $this->at(112, self::R_ASSERTS_IT_ARRAY_STRING_ARRAY_STRING_INT)), 112],
                [$this->message(self::T_MAP_2, $this->at(112, self::R_ASSERTS_IT_ARRAY_STRING_ARRAY_STRING_INT)), 112],
                [$this->message(self::T_MAP_2, $this->at(118, 'asserts it list<array<string, int>|null> in an inline @var over keys PHPStan does not know')), 118],
            ]);
    }

    #[Test]
    public function aWholeWriteInAnyStatementListReplacesTheWritesBeforeIt(): void
    {
        $this->analyseFixture('KillsBKills.php', [
                [$this->message(self::T_MAP, $this->at(119, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 119],
                [$this->message(self::T_MAP, $this->at(127, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 127],
                [$this->message(self::T_MAP, $this->at(137, self::R_ASSERTS_IT_ARRAY_STRING_INT_IN_AN_INLINE)), 137],
                [$this->message('The result of iterator_to_array()', $this->at(146, 'reads its keys with foreach')), 146],
                [$this->message('The result of iterator_to_array()', $this->at(150, 'reads its keys with foreach')), 150],
            ]);
    }

    #[Test]
    public function returnsAndYieldsWithNothingToDeclareThemByAreNotReported(): void
    {
        $this->analyseFixture('KillsBReturns.php', []);
    }

    protected function getRule(): Rule
    {
        return new ForbidNumericStringArrayKeyRule();
    }

    protected function getCollectors(): array
    {
        return [new NumericStringArrayKeyCollector(self::createReflectionProvider(), self::getContainer()->getByType(FileTypeMapper::class)), new NumericStringArrayKeyWritesCollector(), new ArrowFunctionSpanCollector()];
    }

    /**
     * The fixture is loaded first so its classes are known to the reflection provider, as autoloaded classes are.
     *
     * @param list<array{string, int}> $errors
     */
    private function analyseFixture(string $fixture, array $errors): void
    {
        require_once self::FIXTURES . $fixture;

        $this->analyse([self::FIXTURES . $fixture], $errors);
    }

    private function at(int $line, string $text): string
    {
        return 'line ' . $line . ' ' . $text;
    }

    private function message(string $target, string $reason): string
    {
        return $target . ' is keyed by a string that may be all digits, which PHP stores as an int key, but ' . $reason . '. '
            . 'Declare its keys array-key and cast a key to string where one is read, or key it by a value that cannot be all digits. '
            . 'See docs/phpstan-rules/forbid-numeric-string-array-key.md.';
    }
}
