<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Rector;

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Defence for the class "a shipped Rector config names a set constant the bundled Rector
 * has already deprecated" (#547). Rector deprecates a `SetList` constant one release before
 * it removes it, and the daily dependency update rebuilds the phar and then runs the Rector
 * lane, which failed on the removed `SetList::EARLY_RETURN` the day it went. A deprecated
 * constant still works, so no boot test sees it; its docblock is the only warning, and this
 * test reads that docblock from the committed `vendor-phar/rector.phar`.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class ShippedRectorConfigsUseNoDeprecatedSetTest extends TestCase
{
    private const string LIBRARY = __DIR__ . '/../../..';

    private const string PHAR_SET_LIST = 'phar://' . self::LIBRARY . '/vendor-phar/rector.phar/vendor/rector/rector/src/Set/ValueObject/SetList.php';

    private const string SET_LIST = 'SetList';

    #[Test]
    #[DataProvider('shippedConfigs')]
    public function aShippedConfigNamesNoSetConstantTheBundledRectorDeprecates(string $config): void
    {
        self::assertSame(
            [],
            array_values(array_intersect($this->setConstantsUsedBy($config), $this->deprecatedSetConstants())),
            basename($config) . ' names a SetList constant the bundled Rector marks @deprecated; the next Rector release removes it',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shippedConfigs(): iterable
    {
        foreach (array_filter(\Safe\glob(self::LIBRARY . '/configDefaults/generic/rector-*.php'), is_string(...)) as $file) {
            yield basename($file) => [$file];
        }
    }

    /**
     * The constants the config reads from `SetList`. Its comments explain what is left out, so a
     * constant named only in a comment is not used.
     *
     * @return list<string>
     */
    private function setConstantsUsedBy(string $config): array
    {
        $tokens = $this->codeTokens(\Safe\file_get_contents($config));
        $used   = [];
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            $name = $tokens[$index + 2] ?? null;
            if (self::SET_LIST !== $token->text || !$next instanceof PhpToken || !$name instanceof PhpToken) {
                continue;
            }

            if ($next->is(T_DOUBLE_COLON) && $name->is(T_STRING)) {
                $used[] = $name->text;
            }
        }

        return array_values(array_unique($used));
    }

    /**
     * @return list<string>
     */
    private function deprecatedSetConstants(): array
    {
        $deprecated = [];
        $pending    = false;
        $tokens     = $this->tokensWithoutWhitespace(\Safe\file_get_contents(self::PHAR_SET_LIST));
        foreach ($tokens as $index => $token) {
            if ($token->is(T_DOC_COMMENT)) {
                $pending = str_contains($token->text, '@deprecated');

                continue;
            }

            $next = $tokens[$index + 1] ?? null;
            if ($pending && $token->is(T_STRING) && $next instanceof PhpToken && $next->is('=')) {
                $deprecated[] = $token->text;
                $pending      = false;
            }
        }

        return $deprecated;
    }

    /**
     * @return list<PhpToken>
     */
    private function codeTokens(string $source): array
    {
        return array_values(array_filter(
            $this->tokensWithoutWhitespace($source),
            static fn (PhpToken $token): bool => !$token->is([T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * @return list<PhpToken>
     */
    private function tokensWithoutWhitespace(string $source): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => !$token->is(T_WHITESPACE),
        ));
    }
}
