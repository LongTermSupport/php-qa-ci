<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Rector;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PhpToken;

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

    private const string PHAR_SOURCE = 'phar://' . self::LIBRARY . '/vendor-phar/rector.phar/vendor/rector/rector/src/Set/ValueObject/';

    private const string SET_CLASS_PATTERN = '/\bSetList::([A-Z][A-Z0-9_]*)\b/';

    private const string DEPRECATED_CONSTANT_PATTERN = '/@deprecated(?:(?!\*\/).)*\*\/\s*public const (?:string )?([A-Z][A-Z0-9_]*)\s*=/s';

    /**
     * @return iterable<string, array{string}>
     */
    public static function shippedConfigs(): iterable
    {
        $files = \Safe\glob(self::LIBRARY . '/configDefaults/generic/rector-*.php');
        foreach ($files as $file) {
            yield \basename($file) => [$file];
        }
    }

    #[Test]
    #[DataProvider('shippedConfigs')]
    public function aShippedConfigNamesNoSetConstantTheBundledRectorDeprecates(string $config): void
    {
        $deprecated = $this->deprecatedConstants('SetList.php');

        \Safe\preg_match_all(self::SET_CLASS_PATTERN, $this->codeWithoutComments($config), $matches);
        $used = \array_values(\array_unique($matches[1]));

        self::assertSame(
            [],
            \array_values(\array_intersect($used, $deprecated)),
            \basename($config) . ' names a SetList constant the bundled Rector marks @deprecated; the next Rector release removes it',
        );
    }

    /**
     * A config's comments explain what is left out, so a constant named only in a comment is not used.
     */
    private function codeWithoutComments(string $file): string
    {
        $code = '';
        foreach (PhpToken::tokenize(\Safe\file_get_contents($file)) as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            $code .= $token->text;
        }

        return $code;
    }

    /**
     * @return list<string>
     */
    private function deprecatedConstants(string $file): array
    {
        \Safe\preg_match_all(self::DEPRECATED_CONSTANT_PATTERN, \Safe\file_get_contents(self::PHAR_SOURCE . $file), $matches);

        return \array_values($matches[1]);
    }
}
