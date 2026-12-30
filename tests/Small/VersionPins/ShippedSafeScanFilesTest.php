<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\VersionPins;

use LTS\PHPQA\VersionPins\SafeScanFilesDetector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #591: composer-require-checker skips a scan file that is not there without a
 * word, so each safe entry this package configures has to match the file the
 * installed safe loads.
 *
 * @internal
 */
#[CoversClass(SafeScanFilesDetector::class)]
#[Small]
final class ShippedSafeScanFilesTest extends TestCase
{
    private const string GENERATED = 'vendor/thecodingmachine/safe/generated';

    #[Test]
    #[DataProvider('configs')]
    public function everySafeEntryMatchesTheFileSafeLoads(string $config): void
    {
        $root    = \dirname(__DIR__, 3);
        $decoded = \Safe\json_decode(\Safe\file_get_contents($root . '/' . $config), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['scan-files'] ?? null);

        $detector  = new SafeScanFilesDetector();
        $unmatched = [];
        $judged    = 0;
        foreach ($decoded['scan-files'] as $entry) {
            self::assertIsString($entry);
            // safe's entries are <generated>/<version>/<name>.php
            if (\dirname($entry, 2) !== self::GENERATED) {
                continue;
            }

            ++$judged;
            $name    = basename($entry);
            $version = $detector->loadedVersionDir(
                \Safe\file_get_contents($root . '/' . self::GENERATED . '/' . $name),
                \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION,
            );
            $loaded  = self::GENERATED . '/' . $version . '/' . $name;
            if (null === $version || !is_file($root . '/' . $loaded) || !fnmatch($entry, $loaded, \FNM_PATHNAME)) {
                $unmatched[] = $entry . ' does not match ' . $loaded;
            }
        }

        self::assertGreaterThan(0, $judged);
        self::assertSame([], $unmatched);
    }

    /** @return iterable<string, array{string}> */
    public static function configs(): iterable
    {
        yield 'shipped to consumers' => ['configDefaults/generic/composerRequireChecker.json'];
        yield 'this repository' => ['qaConfig/composerRequireChecker.json'];
    }
}
