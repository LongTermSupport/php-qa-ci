<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * #585: a redirect stub runs nothing, so it exits 126, the code for "cannot
 * execute". A caller such as an editor hook's lint step then reads "not
 * checked" rather than a finding about the file. The first line it prints is
 * the one such a caller quotes.
 *
 * @internal
 */
#[CoversNothing]
#[Small]
final class RedirectStubExitCodeTest extends TestCase
{
    #[Test]
    #[DataProvider('stubs')]
    public function aRedirectStubSaysItDidNotRun(string $stub): void
    {
        $root    = \dirname(__DIR__, 3);
        $process = new Process(['bash', $root . '/bin/' . $stub], $root, ['COMPOSER_RUNTIME_BIN_DIR' => $root . '/bin']);
        $process->run();

        self::assertSame(126, $process->getExitCode());
        self::assertStringContainsString('is managed by php-qa-ci. Run it via the QA pipeline', strtok($process->getOutput(), "\n") ?: '');
    }

    /** @return iterable<string, array{string}> */
    public static function stubs(): iterable
    {
        yield 'phpstan' => ['phpstan'];

        yield 'php-cs-fixer' => ['php-cs-fixer'];

        yield 'infection' => ['infection'];

        yield 'composer-require-checker' => ['composer-require-checker'];
    }
}
