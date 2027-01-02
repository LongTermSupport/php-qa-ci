<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyReader;
use LTS\PHPQA\PHPStan\Rules\CacheKeyVariableCallCollector;
use LTS\PHPQA\PHPStan\Rules\CacheKeyVariableWriteCollector;
use LTS\PHPQA\PHPStan\Rules\ClassNameVariableWriteCollector;
use LTS\PHPQA\PHPStan\Rules\ForbidCacheKeyReservedCharacterRule;
use LTS\PHPQA\PHPStan\Rules\ForbidCacheKeyReservedCharacterVariableRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * @extends RuleTestCase<ForbidCacheKeyReservedCharacterVariableRule>
 *
 * @internal
 */
#[CoversClass(ForbidCacheKeyReservedCharacterVariableRule::class)]
#[CoversClass(CacheKeyVariableWriteCollector::class)]
#[CoversClass(CacheKeyVariableCallCollector::class)]
#[CoversClass(\LTS\PHPQA\PHPStan\Rules\CacheKeyBlockCollector::class)]
#[CoversClass(CacheKeyReader::class)]
#[UsesClass(ForbidCacheKeyReservedCharacterRule::class)]
#[UsesClass(ClassNameVariableWriteCollector::class)]
#[Small]
final class ForbidCacheKeyReservedCharacterVariableRuleTest extends RuleTestCase
{
    private const string FIXTURE = __DIR__ . '/../../../assets/PHPStan/CacheKeyReservedCharacter/CacheKeys.php';

    private const string PATHS = __DIR__ . '/../../../assets/PHPStan/CacheKeyReservedCharacter/CacheKeyPaths.php';

    #[Test]
    public function aKeyPutTogetherInAVariableIsReportedAtTheCall(): void
    {
        require_once self::FIXTURE;

        $expected = [];
        foreach (\Safe\file(self::FIXTURE) as $index => $line) {
            \assert(\is_string($line));
            $found = [];
            if (1 !== \Safe\preg_match('~// variable (\S+) (\w+) (\d+)$~', rtrim($line), $found)) {
                continue;
            }

            \assert(isset($found[1], $found[2], $found[3]));
            $expected[] = [
                \sprintf(
                    'Cache key in $%s (line %s), passed to %s(), holds "%s", which PSR-6 reserves: '
                    . 'a validating cache throws on it. See docs/phpstan-rules/forbid-cache-key-reserved-character.md.',
                    $found[2],
                    $found[3],
                    str_contains($line, 'getItems') ? 'getItems' : 'delete',
                    $found[1],
                ),
                $index + 1,
            ];
        }

        self::assertCount(3, $expected);
        $this->analyse([self::FIXTURE], $expected);
    }

    /** Each call marked `variable:` is reported, naming the line marked `write:` with its label. */
    #[Test]
    public function onlyAValueThatSurelyReachesTheCallIsReported(): void
    {
        require_once self::FIXTURE;
        require_once self::PATHS;

        $lines  = \Safe\file(self::PATHS);
        $writes = [];
        foreach ($lines as $index => $line) {
            \assert(\is_string($line));
            $found = [];
            if (1 === \Safe\preg_match('~write:(\w+)~', $line, $found)) {
                \assert(isset($found[1]));
                $writes[$found[1]] = $index + 1;
            }
        }

        $expected = [];
        foreach ($lines as $index => $line) {
            \assert(\is_string($line));
            $found = [];
            if (1 !== \Safe\preg_match('~variable: (\S+) (\w+) (\w+)~', $line, $found)) {
                continue;
            }

            \assert(isset($found[1], $found[2], $found[3], $writes[$found[3]]));
            $expected[] = [
                \sprintf(
                    'Cache key in $%s (line %s), passed to delete(), holds "%s", which PSR-6 reserves: '
                    . 'a validating cache throws on it. See docs/phpstan-rules/forbid-cache-key-reserved-character.md.',
                    $found[2],
                    $writes[$found[3]],
                    $found[1],
                ),
                $index + 1,
            ];
        }

        self::assertCount(8, $expected);
        $this->analyse([self::PATHS], $expected);
    }

    #[Test]
    public function theRuleAndItsCollectorsAreInTheDefaultSet(): void
    {
        $neon = \Safe\file_get_contents(__DIR__ . '/../../../../rules-default.neon');

        self::assertStringContainsString('    - ' . ForbidCacheKeyReservedCharacterVariableRule::class . "\n", $neon);
        self::assertStringContainsString('class: ' . CacheKeyVariableWriteCollector::class . "\n", $neon);
        self::assertStringContainsString('class: ' . CacheKeyVariableCallCollector::class . "\n", $neon);
    }

    protected function getRule(): Rule
    {
        return new ForbidCacheKeyReservedCharacterVariableRule();
    }

    protected function getCollectors(): array
    {
        return [
            new CacheKeyVariableWriteCollector(self::createReflectionProvider()),
            new CacheKeyVariableCallCollector(),
            new \LTS\PHPQA\PHPStan\Rules\CacheKeyBlockCollector(),
        ];
    }
}
