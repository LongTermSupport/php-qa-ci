<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane;

use LTS\PHPQA\Pipeline\Config\Dto\QaConfigDto;
use LTS\PHPQA\Pipeline\Config\PlatformEnum;
use LTS\PHPQA\Pipeline\Lane\TwigLintTool;
use LTS\PHPQA\Pipeline\Tool\ToolOutcomeEnum;
use LTS\PHPQA\Tests\Support\ContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(TwigLintTool::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\ConfigPathResolver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\DeadCodeOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\InfectionOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\PhpUnitOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\ProjectPathsDto::class)]
#[UsesClass(QaConfigDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\Dto\TypeCoverageOptionsDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\EnvironmentReader::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\QaConfigBuilder::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Config\CoverageDriverEnum::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\Dto\ProcessSpecDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Lane\OwnTwigDirectories::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\LogArchiver::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Process\PhpInvoker::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\Dto\ToolResultDto::class)]
#[UsesClass(\LTS\PHPQA\Pipeline\Tool\ToolContext::class)]
#[UsesClass(\LTS\PHPQA\Changelog\ReleaseVersionPolicy::class)]
#[Small]
#[UsesClass(\LTS\PHPQA\ComposerPlugin\ChildExit::class)]
final class TwigLintToolTest extends TestCase
{
    private const string SYMFONY_TWIG_BUNDLE = 'vendor/symfony/twig-bundle';

    private const string TEMPLATES = 'templates';

    private const string NEVER_RAN = 'lint:twig itself never ran';

    private const string NO_OWN_DIRECTORY = 'no template directory of its own';

    private const string CONSOLE_LISTING = "Available commands:\n  lint:twig  Lint a Twig template\n";

    private ContextFactory $factory;

    protected function setUp(): void
    {
        $this->factory = ContextFactory::create();
    }

    protected function tearDown(): void
    {
        $this->factory->project->remove();
    }

    #[Test]
    public function aGenericProjectIsSkippedWithoutRunningAnything(): void
    {
        $result = new TwigLintTool()->run($this->factory->context());

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame('not a Symfony project', $result->summary);
        self::assertSame([], $this->factory->processes->specs);
    }

    #[Test]
    public function aConsoleWithoutLintTwigIsSkipped(): void
    {
        $this->factory->processes->willSucceed("Available commands:\n  cache:clear\n");
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);

        $result = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertStringContainsString('Twig Lint not found in bin/console, skipping', $this->factory->output->fetch());
        self::assertCount(1, $this->factory->processes->specs, 'only the command listing ran');
        self::assertFalse($this->factory->processes->lastSpec()->streamOutput, 'the listing is captured, not streamed');
        self::assertSame(
            ['/usr/bin/php', '-d', 'memory_limit=4G', '-d', 'display_errors=stderr', '-f', 'bin/console', '--'],
            $this->factory->processes->lastSpec()->command,
        );
    }

    /** Without the bundle there is nothing to lint, so the console is not asked, nor booted. */
    #[Test]
    public function aMissingTwigBundleIsSkippedWithoutRunningTheConsole(): void
    {
        $result = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertStringContainsString('Twig Not Installed, nothing to do', $this->factory->output->fetch());
        self::assertSame([], $this->factory->processes->specs);
    }

    /** A console that cannot list its commands has not said there is no lint:twig. */
    #[Test]
    public function aConsoleThatCrashesFailsTheLaneWithItsAnswer(): void
    {
        $this->factory->processes->willFail(255, "PHP Fatal error: the container did not build\n\n");
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);

        $result  = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));
        $printed = $this->factory->output->fetch();

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('bin/console could not list its commands (exit 255)', $result->summary);
        self::assertStringStartsWith(
            "bin/console could not list its commands, so no template was linted:\nPHP Fatal error: the container did not build\n\n🪪  " . TwigLintTool::IDENTIFIER,
            $printed,
        );
    }

    #[Test]
    public function aCleanLintPassesAndRunsLintTwigOverTheTwigDirectories(): void
    {
        $this->factory->processes->willSucceed(self::CONSOLE_LISTING)->willSucceed('All 3 Twig files contain valid syntax.');
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);
        $this->factory->project->mkdir(self::TEMPLATES);

        $root = $this->factory->project->path;

        $result = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));

        self::assertSame(ToolOutcomeEnum::Passed, $result->outcome);
        self::assertSame(
            ['/usr/bin/php', '-d', 'memory_limit=4G', '-d', 'display_errors=stderr', '-f', 'bin/console', '--', 'lint:twig', $root . '/templates'],
            $this->factory->processes->lastSpec()->command,
        );
        self::assertSame($root, $this->factory->processes->lastSpec()->cwd);
        self::assertTrue($this->factory->processes->lastSpec()->streamOutput);
        self::assertStringNotContainsString(TwigLintTool::IDENTIFIER, $this->factory->output->fetch());
    }

    #[Test]
    public function configuredTwigDirectoriesArePassedInOrder(): void
    {
        $this->factory->processes->willSucceed(self::CONSOLE_LISTING)->willSucceed();
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);
        $this->factory->project->mkdir(self::TEMPLATES);
        $this->factory->project->mkdir('src/Resources/views');

        $root   = $this->factory->project->path;
        $config = $this->factory->builder(platform: PlatformEnum::Symfony)->withTwigDirectories('templates', 'src/Resources/views')->build();

        new TwigLintTool()->run($this->factory->context($config));

        self::assertSame(
            ['--', 'lint:twig', $root . '/templates', $root . '/src/Resources/views'],
            \array_slice($this->factory->processes->lastSpec()->command, 7),
        );
    }

    #[Test]
    public function aProjectWhoseOnlyTwigDirectoryIsUnderVendorIsSkippedLoudly(): void
    {
        $this->factory->processes->willSucceed(self::CONSOLE_LISTING);
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);

        $config = $this->factory->builder(platform: PlatformEnum::Symfony)->withTwigDirectories('vendor/acme/pkg/templates')->build();

        $result = new TwigLintTool()->run($this->factory->context($config));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame(self::NO_OWN_DIRECTORY, $result->summary);
        self::assertStringContainsString(self::NO_OWN_DIRECTORY, $this->factory->output->fetch());
        self::assertCount(1, $this->factory->processes->specs, self::NEVER_RAN);
    }

    #[Test]
    public function aProjectWhoseTemplatesDirectoryDoesNotExistIsSkippedLoudly(): void
    {
        $this->factory->processes->willSucceed(self::CONSOLE_LISTING);
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);

        $result = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));

        self::assertSame(ToolOutcomeEnum::Skipped, $result->outcome);
        self::assertSame(self::NO_OWN_DIRECTORY, $result->summary);
        self::assertStringContainsString(self::NO_OWN_DIRECTORY, $this->factory->output->fetch());
        self::assertCount(1, $this->factory->processes->specs, self::NEVER_RAN);
    }

    #[Test]
    public function aNonZeroExitFailsWithTheIdentifierTrailer(): void
    {
        $this->factory->processes->willSucceed(self::CONSOLE_LISTING)->willFail(1, 'Unexpected token in templates/base.html.twig');
        $this->factory->project->mkdir(self::SYMFONY_TWIG_BUNDLE);
        $this->factory->project->mkdir(self::TEMPLATES);

        $result = new TwigLintTool()->run($this->factory->context($this->symfonyConfig()));

        self::assertSame(ToolOutcomeEnum::Failed, $result->outcome);
        self::assertSame('Twig Lint failed (exit 1)', $result->summary);
        self::assertStringContainsString(TwigLintTool::IDENTIFIER, $this->factory->output->fetch());
    }

    #[Test]
    public function nameAndIdentifierAreStable(): void
    {
        $tool = new TwigLintTool();

        self::assertSame('twigLint', $tool->name());
        self::assertSame('phpqaci.twigLint', $tool->identifier());
    }

    private function symfonyConfig(): QaConfigDto
    {
        return $this->factory->builder(platform: PlatformEnum::Symfony)->build();
    }
}
