<?php

declare(strict_types=1);

namespace LTS\PHPQA\Pipeline\Lane\ComposerChecks;

use Safe\Exceptions\FilesystemException;
use Safe\Exceptions\JsonException;

/**
 * Which packages a composer.lock ties together: what each locked package names in `require` and
 * in `conflict`, production and dev. A lock that is missing or cannot be read connects nothing and
 * says why, so a claim resting on it fails.
 *
 * @internal
 */
final readonly class LockedLinks
{
    /** The lock's list of production packages. */
    private const string PACKAGES = 'packages';

    /** A package's link map of what it needs. */
    private const string REQUIRE = 'require';

    /** A package's link map of what it refuses. */
    private const string CONFLICT = 'conflict';

    /**
     * @param array<array-key, array{require: list<string>, conflict: list<string>}> $packages
     */
    private function __construct(
        private array $packages,
        public ?string $unavailable = null,
    ) {
    }

    public static function fromLockFile(string $path): self
    {
        if (!is_file($path)) {
            return new self([], 'there is no composer.lock');
        }

        try {
            $lock = \Safe\json_decode(\Safe\file_get_contents($path), true);
        } catch (FilesystemException|JsonException $exception) {
            return new self([], 'composer.lock could not be read: ' . $exception->getMessage());
        }

        $locked = \is_array($lock) ? $lock[self::PACKAGES] ?? null : null;
        if (!\is_array($lock) || !\is_array($locked)) {
            return new self([], 'composer.lock holds no list of packages');
        }

        $dev      = $lock['packages-dev'] ?? null;
        $packages = [];
        foreach ([...array_values($locked), ...array_values(\is_array($dev) ? $dev : [])] as $package) {
            if (!\is_array($package) || !\is_string($package['name'] ?? null)) {
                continue;
            }

            $packages[strtolower($package['name'])] = [
                self::REQUIRE  => self::names($package[self::REQUIRE] ?? null),
                self::CONFLICT => self::names($package[self::CONFLICT] ?? null),
            ];
        }

        return new self($packages);
    }

    /**
     * True when $parent, or a package it requires however far down, names $package in `require`
     * or `conflict`. A conflict is not followed further: what is refused is not installed.
     */
    public function connects(string $parent, string $package): bool
    {
        $wanted  = strtolower($package);
        $queue   = [strtolower($parent)];
        $visited = [];
        while ([] !== $queue) {
            $name = array_pop($queue);
            if (isset($visited[$name]) || !isset($this->packages[$name])) {
                continue;
            }

            $visited[$name]                                          = true;
            [self::REQUIRE => $require, self::CONFLICT => $conflict] = $this->packages[$name];
            if (\in_array($wanted, $require, true) || \in_array($wanted, $conflict, true)) {
                return true;
            }

            $queue = [...$queue, ...$require];
        }

        return false;
    }

    /** @return list<string> the package names of a lock entry's link map */
    private static function names(mixed $links): array
    {
        if (!\is_array($links)) {
            return [];
        }

        return array_map(static fn (int|string $name): string => strtolower((string)$name), array_keys($links));
    }
}
