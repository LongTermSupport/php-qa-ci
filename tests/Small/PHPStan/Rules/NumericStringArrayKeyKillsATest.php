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
        self::assertSame('', $this->findings('KillsAWrites'));
    }

    #[Test]
    public function arraysHeldElsewhereAreFollowed(): void
    {
        self::assertSame('', $this->findings('KillsAHeld'));
    }

    #[Test]
    public function declarationsOfEveryShapeAreRead(): void
    {
        self::assertSame('', $this->findings('KillsADeclarations'));
    }

    #[Test]
    public function keysThatStayUnreadAreNotReported(): void
    {
        self::assertSame('', $this->findings('KillsAKept'));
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
