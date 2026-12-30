<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\PhpCsFixer;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * #566: on a loaded host a healthy PHP CS Fixer worker outlives the tool's own
 * 120 second limit, and the whole run fails. The shipped config is read by the
 * shipped PHAR's classes.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class ShippedConfigWorkerTimeoutTest extends TestCase
{
    private const int LOADED_HOST_SECONDS = 600;

    #[Test]
    public function aWorkerIsGivenTenMinutes(): void
    {
        $library = \dirname(__DIR__, 3);
        $process = new Process(
            [
                \PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-r',
                'require $argv[1]; $config = require $argv[2]; echo $config->getParallelConfig()->getProcessTimeout();',
                '--',
                'phar://' . $library . '/vendor-phar/php-cs-fixer.phar/vendor/autoload.php',
                $library . '/configDefaults/generic/php_cs.php',
            ],
            $library,
        );
        $process->mustRun();

        self::assertSame((string)self::LOADED_HOST_SECONDS, $process->getOutput());
    }
}
