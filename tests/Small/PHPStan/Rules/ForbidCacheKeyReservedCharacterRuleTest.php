<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\CacheKeyReader;
use LTS\PHPQA\PHPStan\Rules\ForbidCacheKeyReservedCharacterRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<ForbidCacheKeyReservedCharacterRule>
 *
 * @internal
 */
#[CoversClass(ForbidCacheKeyReservedCharacterRule::class)]
#[CoversClass(CacheKeyReader::class)]
#[Small]
final class ForbidCacheKeyReservedCharacterRuleTest extends RuleTestCase
{
    /** The main shapes, and the cache interfaces both fixtures use. */
    private const string FIXTURE = __DIR__ . '/../../../assets/PHPStan/CacheKeyReservedCharacter/CacheKeys.php';

    /** The further shapes of a key and of a write; it uses the first fixture's interfaces. */
    private const string PATHS = __DIR__ . '/../../../assets/PHPStan/CacheKeyReservedCharacter/CacheKeyPaths.php';

    #[Test]
    public function aKeyWhoseWrittenPartsHoldAReservedCharacterIsReported(): void
    {
        $this->assertReportsMarkedLines(self::FIXTURE, 8);
    }

    #[Test]
    public function eachShapeOfAWrittenKeyIsReadAndNothingElse(): void
    {
        $this->assertReportsMarkedLines(self::PATHS, 11);
    }

    #[Test]
    public function theRuleIsInTheDefaultSet(): void
    {
        $neon = \Safe\file_get_contents(__DIR__ . '/../../../../rules-default.neon');

        self::assertStringContainsString('    - ' . ForbidCacheKeyReservedCharacterRule::class . "\n", $neon);
    }

    protected function getRule(): Rule
    {
        return new ForbidCacheKeyReservedCharacterRule();
    }

    private function assertReportsMarkedLines(string $fixture, int $count): void
    {
        require_once self::FIXTURE;
        require_once $fixture;

        $expected = [];
        foreach (\Safe\file($fixture) as $index => $line) {
            \assert(\is_string($line));
            $found = [];
            $call  = [];
            if (1 !== \Safe\preg_match('~(\w+)\(.*// reported (\S+)$~', rtrim($line), $found)) {
                continue;
            }

            \assert(isset($found[1], $found[2]));
            $method     = \Safe\preg_match('~->(\w+)\(~', $line, $call);
            \assert(1 === $method && isset($call[1]));
            $expected[] = [
                \sprintf(
                    'Cache key passed to %s() holds "%s", which PSR-6 reserves: a validating cache throws on it. '
                    . 'See docs/phpstan-rules/forbid-cache-key-reserved-character.md.',
                    $call[1],
                    $found[2],
                ),
                $index + 1,
            ];
        }

        self::assertCount($count, $expected);
        $this->analyse([$fixture], $expected);
    }
}
