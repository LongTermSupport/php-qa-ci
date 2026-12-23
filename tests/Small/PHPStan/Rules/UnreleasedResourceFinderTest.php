<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Attribute\RequiresTeardown;
use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseDetector;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseScanner;
use LTS\PHPQA\PHPStan\Rules\TeardownAttributeReader;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use LTS\PHPQA\PHPStan\Rules\UnreleasedResourceFinder;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\ScratchDatabase;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\StartedProcess;
use LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown\TempDirectory;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The judgement both teardown rules report from, over the fixtures under
 * tests/assets/PHPStan/RequiresTeardown. The rules' own tests cover every case; this pins
 * what the finder hands them: each unreleased creation with its teardown, and each
 * unreleased raw creation line.
 *
 * @internal
 */
#[CoversClass(UnreleasedResourceFinder::class)]
#[UsesClass(ResourceReleaseDetector::class)]
#[UsesClass(ResourceReleaseScanner::class)]
#[UsesClass(TeardownAttributeReader::class)]
#[UsesClass(TestCodeDetector::class)]
#[UsesClass(CreatorCallDto::class)]
#[UsesClass(RequiresTeardown::class)]
#[Small]
final class UnreleasedResourceFinderTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    private const string FIXTURES = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardown/';

    public function testItReturnsEachUnreleasedCreationWithItsTeardown(): void
    {
        $file = self::FIXTURES . 'NeverReleased.php';

        self::assertEquals(
            [
                [new CreatorCallDto(ScratchDatabase::class, 'create', 17, 17), 'drop'],
                [new CreatorCallDto(StartedProcess::class, '__construct', 23, 23), 'stop'],
                [new CreatorCallDto(TempDirectory::class, 'make', 28, 28), 'remove'],
            ],
            $this->finder()->unreleasedCreations($this->classIn($file), $file),
        );
    }

    public function testItReturnsEachUnreleasedRawCreationLine(): void
    {
        $file = self::FIXTURES . 'RawCreateWithoutTeardown.php';

        self::assertSame([19, 24], $this->finder()->unreleasedRawCreationLines($this->classIn($file), $file));
    }

    public function testItReturnsNothingForProductionCode(): void
    {
        $file   = self::REPO_ROOT . '/tests/assets/PHPStan/RequiresTeardownProduction/ProvisionsADatabase.php';
        $finder = new UnreleasedResourceFinder(new TestCodeDetector('/elsewhere'));

        self::assertSame([], $finder->unreleasedCreations($this->classIn($file), $file));
        self::assertSame([], $finder->unreleasedRawCreationLines($this->classIn($file), $file));
    }

    private function finder(): UnreleasedResourceFinder
    {
        return new UnreleasedResourceFinder(new TestCodeDetector(self::REPO_ROOT));
    }

    private function classIn(string $file): Class_
    {
        $nodes = new ParserFactory()->createForHostVersion()->parse(\Safe\file_get_contents($file)) ?? [];
        $class = new NodeFinder()->findFirstInstanceOf(new NodeTraverser(new NameResolver())->traverse($nodes), Class_::class);
        self::assertInstanceOf(Class_::class, $class);

        return $class;
    }
}
