<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Large\Rector;

use LTS\PHPQA\Pipeline\Lane\RectorTool;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Defence for the class "a set the shipped Rector config names stops holding any rules".
 *
 * Rector keeps a retired set constant and points it at an empty set, so a config naming it
 * still boots and the run still passes, having upgraded nothing. Only the output shows it:
 * the shipped config is run over code an earlier PHP version's set rewrites, and the
 * rewrite must happen.
 *
 * @internal
 */
#[CoversNothing]
#[Large]
final class ShippedRectorAppliesThePhpUpgradeSetsTest extends TestCase
{
    /** The php-qa-ci checkout whose shipped config and phar are under test. */
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The probe file, inside the project. */
    private const string PROBE = 'src/Probe.php';

    /** An implicitly nullable parameter, which the PHP 8.4 set declares. */
    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Probe;

        final class Probe
        {
            public function take(int $value = null): ?int
            {
                return $value;
            }
        }

        PHP;

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqa-rector-php-sets');
        $this->project->write('composer.json', '{"name": "probe/probe", "type": "project", "require": {"php": "^8.5"},"autoload": {"psr-4": {"Probe\\\": "src/"}}}');
        $this->project->write(self::PROBE, self::SOURCE);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /** The lane reads this warning, so it has to be the one the shipped Rector prints. */
    #[Test]
    public function theShippedRectorSaysWhenAConfigNamesAnEmptySet(): void
    {
        $this->project->write('rector.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return Rector\Config\RectorConfig::configure()->withSets([Rector\Set\ValueObject\LevelSetList::UP_TO_PHP_85]);

            PHP);
        $process = new Process(
            [\PHP_BINARY, '-d', 'display_errors=stderr', \Safe\realpath(self::REPO_ROOT . '/vendor-phar/rector.phar'), 'process', '--config', 'rector.php', '--clear-cache', '--no-progress-bar', 'src'],
            $this->project->path,
            ['TMPDIR' => $this->project->path],
            null,
            600,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertMatchesRegularExpression(RectorTool::EMPTY_SET_WARNING, $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function theShippedPhpConfigAppliesAnEarlierVersionsUpgrade(): void
    {
        $process = new Process(
            [\PHP_BINARY, '-d', 'display_errors=stderr', \Safe\realpath(self::REPO_ROOT . '/vendor-phar/rector.phar'), 'process', '--config', \Safe\realpath(self::REPO_ROOT . '/configDefaults/generic/rector-php85.php'), '--clear-cache', '--no-progress-bar', 'src'],
            $this->project->path,
            ['TMPDIR' => $this->project->path],
            null,
            600,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertStringContainsString('take(?int $value = null)', $this->project->read(self::PROBE));
    }
}
