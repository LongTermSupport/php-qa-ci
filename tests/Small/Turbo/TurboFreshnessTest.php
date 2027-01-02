<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Turbo;

use LTS\PHPQA\Tests\Support\TempDir;
use LTS\PHPQA\Turbo\TurboFreshness;
use LTS\PHPQA\Turbo\TurboManifest;
use LTS\PHPQA\Turbo\TurboPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The installed Turbo binary and core against the digests the committed manifest pins, over a
 * throwaway vendor-phar directory.
 *
 * @internal
 */
#[CoversClass(TurboFreshness::class)]
#[UsesClass(TurboManifest::class)]
#[UsesClass(TurboPlatform::class)]
#[Small]
final class TurboFreshnessTest extends TestCase
{
    private const string BINARY_PATH = 'linux-gnu-x86_64/phpstan_turbo-8.5.so';

    private const string CORE_PATH = 'linux-gnu-x86_64/phpstan_turbo_core.so';

    private const string BINARY_BYTES = 'the pinned binary';

    private const string CORE_BYTES = 'the pinned core';

    private const string TURBO_DIR = 'turbo-ext/';

    private const string VERSION = '2.3.2';

    private const string MANIFEST = 'turbo-ext.json';

    private const string ALGORITHM = 'sha256';

    private const string MISSING = ' is missing';

    private const string TAIL = ' PHPStan and Rector run without Turbo, and slower. Refresh it with: php bin/turbo-install';

    private const string STALE = ' is stale, its SHA-256 differs from the one vendor-phar/turbo-ext.json pins.';

    private const string PREFIX = 'PHPStan Turbo: vendor-phar/turbo-ext/';

    private TempDir $pharDir;

    protected function setUp(): void
    {
        $this->pharDir = TempDir::create('turbo-freshness');
    }

    protected function tearDown(): void
    {
        $this->pharDir->remove();
    }

    #[Test]
    public function aBinaryAndCoreThatMatchTheManifestAreFresh(): void
    {
        $this->pin();
        $this->install(self::BINARY_BYTES, self::CORE_BYTES);

        self::assertNull($this->freshness()->problem($this->pharDir->path));
    }

    #[Test]
    public function aBinaryWhoseDigestDiffersFromTheManifestIsStaleAndTheMessageGivesTheRefreshCommand(): void
    {
        $this->pin();
        $this->install('a binary from an older PHPStan', self::CORE_BYTES);

        self::assertSame(
            self::PREFIX . self::BINARY_PATH . self::STALE . self::TAIL,
            $this->freshness()->problem($this->pharDir->path),
        );
    }

    #[Test]
    public function aMissingBinaryIsReportedAsMissingWithTheRefreshCommand(): void
    {
        $this->pin();
        $this->pharDir->write(self::TURBO_DIR . self::CORE_PATH, self::CORE_BYTES);

        self::assertSame(
            self::PREFIX . self::BINARY_PATH . self::MISSING . '.' . self::TAIL,
            $this->freshness()->problem($this->pharDir->path),
        );
    }

    #[Test]
    public function aCheckoutWithNoTurboDirectoryAtAllIsMissing(): void
    {
        $this->pin();

        self::assertStringContainsString(self::BINARY_PATH . self::MISSING, (string)$this->freshness()->problem($this->pharDir->path));
    }

    #[Test]
    public function aCoreWhoseDigestDiffersFromTheManifestIsStale(): void
    {
        $this->pin();
        $this->install(self::BINARY_BYTES, 'a core from an older PHPStan');

        self::assertSame(
            self::PREFIX . self::CORE_PATH . self::STALE . self::TAIL,
            $this->freshness()->problem($this->pharDir->path),
        );
    }

    #[Test]
    public function aMissingCoreIsReportedAsMissing(): void
    {
        $this->pin();
        $this->pharDir->write(self::TURBO_DIR . self::BINARY_PATH, self::BINARY_BYTES);

        self::assertSame(
            self::PREFIX . self::CORE_PATH . self::MISSING . '.' . self::TAIL,
            $this->freshness()->problem($this->pharDir->path),
        );
    }

    #[Test]
    public function aHostTheManifestDoesNotCoverIsSilent(): void
    {
        $this->pin();

        self::assertNull(new TurboFreshness(new TurboPlatform('Windows', 'AMD64', '', '8.5', false))->problem($this->pharDir->path));
    }

    #[Test]
    public function aManifestThatPinsNoBuildForTheHostIsSilent(): void
    {
        $this->pharDir->write(self::MANIFEST, new TurboManifest(self::VERSION, [])->toJson());

        self::assertNull($this->freshness()->problem($this->pharDir->path));
    }

    #[Test]
    public function aManifestThatPinsOnlyTheCoreIsSilent(): void
    {
        $this->pharDir->write(self::MANIFEST, new TurboManifest(self::VERSION, [self::CORE_PATH => hash(self::ALGORITHM, self::CORE_BYTES)])->toJson());

        self::assertNull($this->freshness()->problem($this->pharDir->path));
    }

    #[Test]
    public function aDirectoryWithNoManifestIsSilent(): void
    {
        self::assertNull($this->freshness()->problem($this->pharDir->path));
    }

    /** The line is information, so a manifest that cannot be read is said, never thrown at the lane. */
    #[Test]
    public function aManifestThatCannotBeReadIsReportedRatherThanThrown(): void
    {
        $this->pharDir->write(self::MANIFEST, '{not json');

        self::assertStringStartsWith(
            'PHPStan Turbo: cannot check the installed files: ',
            (string)$this->freshness()->problem($this->pharDir->path),
        );
    }

    #[Test]
    public function withoutAPlatformItJudgesTheRunningHost(): void
    {
        $platform = TurboPlatform::fromRuntime();
        $binary   = $platform->binaryPath();
        $core     = $platform->corePath();
        if (null === $binary || null === $core) {
            self::assertNull(new TurboFreshness()->problem($this->pharDir->path), 'a host with no build is silent');

            return;
        }

        $this->pharDir->write(self::MANIFEST, new TurboManifest(self::VERSION, [$binary => hash(self::ALGORITHM, 'b'), $core => hash(self::ALGORITHM, 'c')])->toJson());

        self::assertStringContainsString($binary . self::MISSING, (string)new TurboFreshness()->problem($this->pharDir->path));
    }

    /** The PHP a lane names is the one whose binary is judged, here a musl ZTS one. */
    #[Test]
    public function theNamedPhpsBinaryIsTheOneJudged(): void
    {
        $php = $this->pharDir->write('php', "#!/bin/bash\necho '"
            . '{"os":"Linux","machine":"aarch64","musl":true,"alpine":false,"minor":"8.4","zts":true,"debug":false}'
            . "'\n");
        \Safe\chmod($php, 0o755);
        $binary = 'linux-musl-arm64/phpstan_turbo-8.4-zts.so';
        $core   = 'linux-musl-arm64/phpstan_turbo_core.so';
        $pins   = [$binary => hash(self::ALGORITHM, 'b'), $core => hash(self::ALGORITHM, 'c')];
        $this->pharDir->write(self::MANIFEST, new TurboManifest(self::VERSION, $pins)->toJson());

        self::assertStringContainsString($binary . self::MISSING, (string)new TurboFreshness()->problem($this->pharDir->path, $php));
    }

    private function freshness(): TurboFreshness
    {
        return new TurboFreshness(new TurboPlatform('Linux', 'x86_64', 'gnu', '8.5', false));
    }

    private function pin(): void
    {
        $this->pharDir->write(self::MANIFEST, new TurboManifest(self::VERSION, [
            self::BINARY_PATH => hash(self::ALGORITHM, self::BINARY_BYTES),
            self::CORE_PATH   => hash(self::ALGORITHM, self::CORE_BYTES),
        ])->toJson());
    }

    private function install(string $binary, string $core): void
    {
        $this->pharDir->write(self::TURBO_DIR . self::BINARY_PATH, $binary);
        $this->pharDir->write(self::TURBO_DIR . self::CORE_PATH, $core);
    }
}
