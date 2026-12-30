<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Config;

use LTS\PHPQA\Pipeline\Cli\Exception\UsageException;
use LTS\PHPQA\Pipeline\Config\EnvironmentReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(EnvironmentReader::class)]
#[UsesClass(UsageException::class)]
#[Small]
final class EnvironmentReaderTest extends TestCase
{
    private const string COMPOSER_ALLOWED = 'true';

    #[Test]
    public function anAbsentOrEmptyVariableIsNull(): void
    {
        $env = new EnvironmentReader(['EMPTY' => '']);

        self::assertNull($env->string('EMPTY'));
        self::assertNull($env->string('ABSENT'));
        self::assertSame('x', new EnvironmentReader(['A' => 'x'])->string('A'));
    }

    #[Test]
    #[DataProvider('provideBoolSpellings')]
    public function boolAcceptsTheOneZeroTrueFalseSpellings(string $value, bool $default, bool $expected): void
    {
        self::assertSame($expected, new EnvironmentReader(['V' => $value])->bool('V', $default));
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function provideBoolSpellings(): iterable
    {
        yield '1 is true' => ['1', false, true];
        yield 'true is true' => [self::COMPOSER_ALLOWED, false, true];
        yield 'TRUE is true' => ['TRUE', false, true];
        yield '0 is false' => ['0', true, false];
        yield 'false is false' => ['false', true, false];
    }

    /** A setting read as its default is a value nobody chose. */
    #[Test]
    #[DataProvider('provideMalformedSettings')]
    public function aMalformedSettingIsRefusedByName(string $value, string $read, string $expected): void
    {
        $env = new EnvironmentReader(['V' => $value]);

        $this->expectException(UsageException::class);
        $this->expectExceptionMessageIsOrContains('V="' . $value . '" is not ' . $expected);

        match ($read) {
            'bool'       => $env->bool('V', false),
            'boolOrNull' => $env->boolOrNull('V'),
            default      => $env->int('V', 1),
        };
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideMalformedSettings(): iterable
    {
        yield 'yes is not a switch' => ['yes', 'bool', '1, true, 0 or false'];
        yield 'on is not a switch' => ['on', 'boolOrNull', '1, true, 0 or false'];
        yield 'a percentage' => ['85%', 'int', 'a whole number'];
        yield 'a decimal' => ['90.5', 'int', 'a whole number'];
    }

    /** CI systems set these to values of their own, so anything unrecognised is not set. */
    #[Test]
    public function aVariableAnotherSystemOwnsIsNotRefused(): void
    {
        self::assertFalse(new EnvironmentReader(['CI' => 'woodpecker'])->bool('CI', false));
        self::assertFalse(new EnvironmentReader(['GITHUB_ACTIONS' => 'yes'])->bool('GITHUB_ACTIONS', false));
    }

    #[Test]
    public function boolOrNullDistinguishesAbsentFromFalse(): void
    {
        self::assertNull(new EnvironmentReader([])->boolOrNull('V'));
        self::assertFalse(new EnvironmentReader(['V' => '0'])->boolOrNull('V'));
        self::assertTrue(new EnvironmentReader(['V' => self::COMPOSER_ALLOWED])->boolOrNull('V'));
    }

    #[Test]
    public function intOnlyAcceptsDigits(): void
    {
        self::assertSame(8, new EnvironmentReader(['N' => '8'])->int('N', 4));
        self::assertSame(4, new EnvironmentReader([])->int('N', 4));
    }

    #[Test]
    public function intOrNullIsTheDigitsOrNull(): void
    {
        self::assertSame(8, new EnvironmentReader(['N' => '8'])->intOrNull('N'));
        self::assertSame(0, new EnvironmentReader(['N' => '0'])->intOrNull('N'));
        self::assertNull(new EnvironmentReader(['N' => '8G'])->intOrNull('N'));
        self::assertNull(new EnvironmentReader(['N' => '-1'])->intOrNull('N'));
        self::assertNull(new EnvironmentReader([])->intOrNull('N'));
    }

    #[Test]
    public function ciIsExplicitCiOrClaudeCodeOrNoTty(): void
    {
        self::assertTrue(new EnvironmentReader(['CI' => self::COMPOSER_ALLOWED])->isCi(true, true));
        self::assertTrue(new EnvironmentReader(['CLAUDECODE' => '1'])->isCi(true, true));
        self::assertTrue(new EnvironmentReader([])->isCi(false, true));
        self::assertTrue(new EnvironmentReader([])->isCi(true, false));
        self::assertFalse(new EnvironmentReader([])->isCi(true, true));
        self::assertFalse(new EnvironmentReader(['CI' => 'false'])->isCi(true, true));
    }

    #[Test]
    public function readOnlyIsExplicitQaReadonlyElseGithubActionsElseWritable(): void
    {
        self::assertTrue(new EnvironmentReader(['QA_READONLY' => '1'])->isReadOnly());
        self::assertFalse(new EnvironmentReader(['QA_READONLY' => '0', 'GITHUB_ACTIONS' => self::COMPOSER_ALLOWED])->isReadOnly());
        self::assertTrue(new EnvironmentReader(['GITHUB_ACTIONS' => self::COMPOSER_ALLOWED])->isReadOnly());
        self::assertFalse(new EnvironmentReader([])->isReadOnly());
    }

    #[Test]
    public function aggregateFollowsReadOnlyUnlessFailFastIsForced(): void
    {
        self::assertTrue(new EnvironmentReader([])->isAggregate(true));
        self::assertFalse(new EnvironmentReader(['QA_FAIL_FAST' => '1'])->isAggregate(true));
        self::assertFalse(new EnvironmentReader([])->isAggregate(false));
    }

    #[Test]
    public function fromProcessReadsTheRealEnvironment(): void
    {
        $env = EnvironmentReader::fromProcess();

        self::assertArrayHasKey('PATH', $env);
    }
}
