<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\ComposerChecks;

use LTS\PHPQA\Filesystem\DirectoryTree;
use LTS\PHPQA\Pipeline\Lane\ComposerChecks\ComposerGlobalConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The directories are those of Composer's Factory::getHomeDir().
 *
 * @internal
 */
#[CoversClass(ComposerGlobalConfig::class)]
#[UsesClass(DirectoryTree::class)]
#[Small]
final class ComposerGlobalConfigTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/composer-home-' . bin2hex(random_bytes(8));
        \Safe\mkdir($this->home);
    }

    protected function tearDown(): void
    {
        DirectoryTree::remove($this->home);
    }

    #[Test]
    public function composerHomeIsTakenAsGiven(): void
    {
        $config = new ComposerGlobalConfig(['COMPOSER_HOME' => '/elsewhere', 'HOME' => $this->home]);

        self::assertSame('/elsewhere/config.json', $config->path());
    }

    #[Test]
    public function theXdgDirectoryComesBeforeTheDotDirectory(): void
    {
        \Safe\mkdir($this->home . '/xdg/composer', recursive: true);
        \Safe\mkdir($this->home . '/.composer');

        $config = new ComposerGlobalConfig(['HOME' => $this->home, 'XDG_CONFIG_HOME' => $this->home . '/xdg']);

        self::assertSame($this->home . '/xdg/composer/config.json', $config->path());
    }

    #[Test]
    public function theDotDirectoryIsUsedWhereItIsTheOneThatExists(): void
    {
        \Safe\mkdir($this->home . '/.composer');

        $config = new ComposerGlobalConfig(['HOME' => $this->home, 'XDG_CONFIG_HOME' => $this->home . '/xdg']);

        self::assertSame($this->home . '/.composer/config.json', $config->path());
    }

    #[Test]
    public function withNeitherDirectoryTheXdgOneIsNamed(): void
    {
        $config = new ComposerGlobalConfig(['HOME' => $this->home, 'XDG_DATA_HOME' => '/data']);

        self::assertSame($this->home . '/.config/composer/config.json', $config->path());
    }

    #[Test]
    public function withNoHomeThereIsNoGlobalConfig(): void
    {
        self::assertNull(new ComposerGlobalConfig([])->path());
    }
}
