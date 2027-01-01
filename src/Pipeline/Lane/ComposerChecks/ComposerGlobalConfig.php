<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ComposerChecks;

/**
 * Where Composer's global config.json is, which Composer merges into every
 * project's. The directory is chosen as Composer's Factory::getHomeDir() does.
 *
 * @internal
 */
final readonly class ComposerGlobalConfig
{
    /** @var array<string, string> */
    private array $environment;

    /** @param array<string, string>|null $environment null for this process's */
    public function __construct(?array $environment = null)
    {
        $this->environment = $environment ?? getenv();
    }

    /** The file's path, whether or not it exists; null where no home can be named. */
    public function path(): ?string
    {
        $directory = $this->directory();

        return null === $directory ? null : $directory . '/config.json';
    }

    private function directory(): ?string
    {
        $composerHome = $this->variable('COMPOSER_HOME');
        if (null !== $composerHome) {
            return $composerHome;
        }

        $home = $this->variable('HOME');
        if (null === $home) {
            return null;
        }

        $home = rtrim($home, '/');
        $dirs = [$home . '/.composer'];
        if ($this->usesXdg()) {
            array_unshift($dirs, ($this->variable('XDG_CONFIG_HOME') ?? $home . '/.config') . '/composer');
        }

        return array_find($dirs, static fn (string $dir): bool => is_dir($dir)) ?? $dirs[0];
    }

    private function usesXdg(): bool
    {
        return array_any(array_keys($this->environment), static fn (string $name): bool => str_starts_with($name, 'XDG_'))
            || is_dir('/etc/xdg');
    }

    private function variable(string $name): ?string
    {
        $value = $this->environment[$name] ?? null;

        return '' === $value ? null : $value;
    }
}
