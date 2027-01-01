<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Lane\ComposerChecks;

use LTS\PHPQA\Pipeline\Lane\ComposerChecks\LockedLinks;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** @internal */
#[CoversClass(LockedLinks::class)]
#[Small]
final class LockedLinksTest extends TestCase
{
    /** The package every question starts from. */
    private const string PARENT = 'vendor/parent';

    /** A lock: parent requires middle, which requires and conflicts with others; dev holds one more. */
    private const string LOCK = <<<'JSON'
        {
            "packages": [
                {"name": "vendor/parent", "require": {"vendor/middle": "^1", "php": ">=8.4"}, "conflict": {"vendor/refused": "<2"}, "require-dev": {"vendor/dev-only": "^1"}},
                {"name": "vendor/middle", "require": {"vendor/Leaf": "^1", "vendor/parent": "^1"}, "conflict": {"vendor/old": "<3"}},
                {"name": "vendor/refused", "require": {"vendor/beyond-conflict": "^1"}},
                "not a package"
            ],
            "packages-dev": [
                {"name": "vendor/tool", "require": {"vendor/tool-needs": "^1"}}
            ]
        }
        JSON;

    private TempDir $directory;

    protected function setUp(): void
    {
        $this->directory = TempDir::create('phpqaci-locked-links');
    }

    protected function tearDown(): void
    {
        $this->directory->remove();
    }

    #[Test]
    #[DataProvider('connections')]
    public function aPackageIsConnectedOnlyThroughRequireAndConflictInTheLock(string $parent, string $package, bool $connected): void
    {
        $links = LockedLinks::fromLockFile($this->directory->write('composer.lock', self::LOCK));

        self::assertNull($links->unavailable);
        self::assertSame($connected, $links->connects($parent, $package));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function connections(): iterable
    {
        yield 'required' => [self::PARENT, 'vendor/middle', true];

        yield 'conflicted with' => [self::PARENT, 'vendor/refused', true];

        yield 'required further down' => [self::PARENT, 'vendor/leaf', true];

        yield 'conflicted with further down' => [self::PARENT, 'vendor/old', true];

        yield 'a dev package as parent' => ['vendor/tool', 'vendor/tool-needs', true];

        yield 'unrelated' => [self::PARENT, 'vendor/tool', false];

        yield 'only a dev requirement' => [self::PARENT, 'vendor/dev-only', false];

        yield 'behind a conflict, not a requirement' => [self::PARENT, 'vendor/beyond-conflict', false];

        yield 'the other way round' => ['vendor/leaf', self::PARENT, false];

        yield 'a parent the lock does not hold' => ['vendor/absent', 'vendor/middle', false];
    }

    #[Test]
    #[DataProvider('unusableLocks')]
    public function aLockThatCannotBeReadSaysWhyAndConnectsNothing(?string $contents, string $why): void
    {
        $path = $this->directory->path . '/composer.lock';
        if (null !== $contents) {
            $this->directory->write('composer.lock', $contents);
        }

        $links = LockedLinks::fromLockFile($path);

        self::assertStringContainsString($why, (string)$links->unavailable);
        self::assertFalse($links->connects(self::PARENT, 'vendor/middle'));
    }

    /** @return iterable<string, array{?string, string}> */
    public static function unusableLocks(): iterable
    {
        yield 'missing' => [null, 'there is no composer.lock'];

        yield 'not JSON' => ['{', 'composer.lock is not valid JSON'];

        yield 'not an object' => ['7', 'composer.lock holds no list of packages'];

        yield 'no packages' => ['{}', 'composer.lock holds no list of packages'];
    }
}
