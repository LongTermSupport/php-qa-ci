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
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * @extends RuleTestCase<ForbidCacheKeyReservedCharacterRule>
 *
 * @internal
 */
#[CoversClass(ForbidCacheKeyReservedCharacterRule::class)]
#[UsesClass(CacheKeyReader::class)]
#[Small]
final class ForbidCacheKeyReservedCharacterRuleTest extends RuleTestCase
{
    private const string FIXTURE = __DIR__ . '/../../../assets/PHPStan/CacheKeyReservedCharacter/CacheKeys.php';

    #[Test]
    public function aKeyWhoseWrittenPartsHoldAReservedCharacterIsReported(): void
    {
        require_once self::FIXTURE;

        $expected = [];
        foreach (\Safe\file(self::FIXTURE) as $index => $line) {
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

        self::assertCount(8, $expected);
        $this->analyse([self::FIXTURE], $expected);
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
}
