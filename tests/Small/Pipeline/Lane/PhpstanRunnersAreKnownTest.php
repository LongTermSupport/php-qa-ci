<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A second PHAR reaching a forking PHPStan garbles its analysis, so every lane that hands
 * phpstan.phar a config is tested to hand it no `phar://` path: PhpstanTool and DeadCodeTool.
 * A new file that runs the phar fails here until it is judged and listed.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class PhpstanRunnersAreKnownTest extends TestCase
{
    private const array KNOWN = [
        'DeadCodeTool.php',
        // Asks for parameters or a diagnosis, and reads the config one of the two lanes wrote.
        'Phpstan/DiagnoseTurboProbe.php',
        'Phpstan/DumpParametersTmpDirProbe.php',
        'Phpstan/PhpstanSetupKey.php',
        'PhpstanTool.php',
    ];

    #[Test]
    public function everyPipelineFileThatRunsThePhpstanPharIsKnown(): void
    {
        $lanes = \dirname(__DIR__, 4) . '/src/Pipeline/Lane/';
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lanes)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()
                                             && str_contains(\Safe\file_get_contents($file->getPathname()), "/phpstan.phar'")) {
                $found[] = substr($file->getPathname(), \strlen($lanes));
            }
        }

        sort($found);

        self::assertSame(self::KNOWN, $found);
    }
}
