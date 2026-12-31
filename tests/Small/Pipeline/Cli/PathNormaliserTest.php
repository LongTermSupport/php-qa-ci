<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Pipeline\Cli;

use LTS\PHPQA\Pipeline\Cli\Exception\UsageException;
use LTS\PHPQA\Pipeline\Cli\PathNormaliser;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(PathNormaliser::class)]
#[UsesClass(UsageException::class)]
#[Small]
final class PathNormaliserTest extends TestCase
{
    private const string DOMAIN = 'src/Domain';

    private const string NOT_REFUSED = 'expected UsageException for ';

    private TempDir $project;

    protected function setUp(): void
    {
        $this->project = TempDir::create('phpqaci-path');
        $this->project->mkdir(self::DOMAIN);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    #[Test]
    public function aRelativePathIsReturnedWithoutATrailingSlash(): void
    {
        self::assertSame(self::DOMAIN, new PathNormaliser()->normalise(self::DOMAIN . '/', $this->project->path));
        self::assertSame('src', new PathNormaliser()->normalise('src', $this->project->path . '/'));
    }

    #[Test]
    public function anAbsolutePathUnderTheRootIsRelativised(): void
    {
        self::assertSame(self::DOMAIN, new PathNormaliser()->normalise($this->project->path . '/' . self::DOMAIN, $this->project->path));
    }

    /** Lanes compare the result with names as git lists them, which hold no `.` segment. */
    #[Test]
    public function dotAndEmptySegmentsAreDropped(): void
    {
        $spellings = ['./src/Domain', 'src/./Domain/.', './/src//Domain', $this->project->path . '/./src/Domain'];

        foreach ($spellings as $spelling) {
            self::assertSame(self::DOMAIN, new PathNormaliser()->normalise($spelling, $this->project->path), $spelling);
        }
    }

    #[Test]
    public function theRootSpelledWithDotSegmentsIsRefused(): void
    {
        foreach (['./', './.', $this->project->path . '/.'] as $spelling) {
            try {
                new PathNormaliser()->normalise($spelling, $this->project->path);
                self::fail(self::NOT_REFUSED . $spelling);
            } catch (UsageException $usageException) {
                self::assertStringContainsString('not the project root itself', $usageException->getMessage());
            }
        }
    }

    #[Test]
    public function aParentSegmentIsResolved(): void
    {
        foreach (['src/../src/Domain', $this->project->path . '/src/Domain/../Domain'] as $spelling) {
            self::assertSame(self::DOMAIN, new PathNormaliser()->normalise($spelling, $this->project->path), $spelling);
        }
    }

    #[Test]
    public function aParentSegmentThatLandsOnTheRootOrOutsideItIsRefused(): void
    {
        $refusals = [
            'src/..' => 'not the project root itself',
            '..'     => 'is outside the project root',
        ];
        foreach ($refusals as $spelling => $reason) {
            try {
                new PathNormaliser()->normalise($spelling, $this->project->path);
                self::fail(self::NOT_REFUSED . $spelling);
            } catch (UsageException $usageException) {
                self::assertStringContainsString($reason, $usageException->getMessage(), $spelling);
            }
        }
    }

    /** A lane given a path that is not there finds no file, and a run of no files passes. */
    #[Test]
    public function aPathThatDoesNotExistIsRefused(): void
    {
        foreach (['src/Typo.php', $this->project->path . '/src/Typo.php'] as $missing) {
            try {
                new PathNormaliser()->normalise($missing, $this->project->path);
                self::fail(self::NOT_REFUSED . $missing);
            } catch (UsageException $usageException) {
                self::assertSame(
                    "\nERROR:\n-p path src/Typo.php does not exist under the project root " . $this->project->path . "\n",
                    $usageException->getMessage(),
                );
            }
        }
    }

    #[Test]
    public function theRootItselfIsRefused(): void
    {
        $this->expectException(UsageException::class);
        new PathNormaliser()->normalise('/p', '/p');
    }

    #[Test]
    public function aRelativeRootIsRefused(): void
    {
        $this->expectException(UsageException::class);
        new PathNormaliser()->normalise('.', '/p');
    }

    #[Test]
    public function aPathOutsideTheRootIsRefused(): void
    {
        try {
            new PathNormaliser()->normalise('/elsewhere/src', '/p');
            self::fail('expected UsageException');
        } catch (UsageException $usageException) {
            self::assertStringContainsString('is outside the project root /p', $usageException->getMessage());
        }
    }

    #[Test]
    public function aSiblingWithTheRootAsPrefixIsOutside(): void
    {
        $this->expectException(UsageException::class);
        new PathNormaliser()->normalise('/project2/src', '/project');
    }
}
