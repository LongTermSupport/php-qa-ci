<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Rules\TeardownAttributeReader;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\BootedKernel;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\CustomTeardown;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\ScratchDatabase;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\StartedProcess;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\TempDirectory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the reflection seam that reads a creator's teardown method from its attribute,
 * over real, autoloadable fixture classes. The attribute is never instantiated: its first
 * argument, positional or named `method`, is read, so a project-defined attribute works.
 *
 * @internal
 */
#[CoversClass(TeardownAttributeReader::class)]
#[Small]
final class TeardownAttributeReaderTest extends TestCase
{
    private TeardownAttributeReader $reader;

    protected function setUp(): void
    {
        $this->reader = new TeardownAttributeReader();
    }

    public function testItReadsThePositionalTeardownOfAStaticCreator(): void
    {
        self::assertSame('drop', $this->reader->teardownFor(ScratchDatabase::class, 'create', RequiresTeardown::class));
    }

    public function testItReadsTheNamedTeardownArgument(): void
    {
        self::assertSame('remove', $this->reader->teardownFor(TempDirectory::class, 'make', RequiresTeardown::class));
    }

    public function testItReadsTheTeardownOfACreatorConstructor(): void
    {
        self::assertSame('stop', $this->reader->teardownFor(StartedProcess::class, '__construct', RequiresTeardown::class));
    }

    public function testItMatchesTheMethodNameCaseInsensitivelyAsPhpDoes(): void
    {
        self::assertSame('drop', $this->reader->teardownFor(ScratchDatabase::class, 'CREATE', RequiresTeardown::class));
    }

    public function testItReadsAProjectDefinedAttribute(): void
    {
        self::assertSame('shutdown', $this->reader->teardownFor(BootedKernel::class, 'boot', CustomTeardown::class));
    }

    public function testItIgnoresAnAttributeThatIsNotConfigured(): void
    {
        self::assertNull($this->reader->teardownFor(BootedKernel::class, 'boot', RequiresTeardown::class));
    }

    public function testItReturnsNullForAMethodWithNoAttribute(): void
    {
        self::assertNull($this->reader->teardownFor(BootedKernel::class, 'plain', RequiresTeardown::class, CustomTeardown::class));
    }

    public function testItReturnsNullForAMethodTheClassDoesNotHave(): void
    {
        self::assertNull($this->reader->teardownFor(ScratchDatabase::class, 'missing', RequiresTeardown::class));
    }

    public function testItReturnsNullForAClassThatDoesNotExist(): void
    {
        self::assertNull($this->reader->teardownFor('Acme\Nope\DoesNotExist', 'create', RequiresTeardown::class));
    }
}
