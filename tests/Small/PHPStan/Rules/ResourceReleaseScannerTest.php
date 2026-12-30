<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Dto\CreatorCallDto;
use LTS\PHPQA\PHPStan\Rules\ResourceReleaseScanner;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The AST facts RequireTeardownForCreatedResourceRule judges, read from code parsed and
 * name-resolved the way PHPStan hands it to a rule.
 *
 * @internal
 */
#[CoversClass(ResourceReleaseScanner::class)]
#[UsesClass(CreatorCallDto::class)]
#[Small]
final class ResourceReleaseScannerTest extends TestCase
{
    private const string CODE = <<<'PHP_WRAP'
        <?php
        namespace Acme\App\Tests;
        use Acme\App\Support\Database;
        #[\Attribute]
        final class Marker {}
        final class SampleTest extends BaseTest
        {
            public function testCreates(): void
            {
                $database = Database::create();
                $self = self::make();
                $static = static::make();
                $parent = parent::make();
                $process = new Process();
                $class = 'Dyn';
                $class::create();
                new $class();
                $closure = static function (): void { Database::create(); };
                $object = new class {};
            }

            public function testExits(): void
            {
                try {
                } finally {
                    $this->release();
                }
                register_shutdown_function(static function (): void {});
                \Acme\App\Tests\Cleanup::defer();
                Database::create();
                try {
                } finally {
                    query('DROP SCHEMA x');
                }
                try {
                } finally {
                    $this->unrelated();
                }
            }

            public function testRaw(\PDO $connection, string $name): void
            {
                $connection->query('CREATE DATABASE one');
                $connection->query("Create   Schema {$name}");
                $connection->query('CREATE TABLE three');
                $later = static fn (): string => 'CREATE DATABASE four';
            }

            #[Marker]
            public static function make(): self
            {
                return new self();
            }

            protected function tearDown(): void
            {
                $this->release();
            }

            private function release(): void
            {
                $this->drop();
            }

            private function unrelated(): void
            {
            }
        }
        PHP_WRAP;

    private const string MAKE = 'make';

    private const string DROP = 'drop';

    private ResourceReleaseScanner $scanner;

    private Class_ $class;

    protected function setUp(): void
    {
        $this->scanner = new ResourceReleaseScanner();
        $nodes         = new ParserFactory()->createForHostVersion()->parse(self::CODE) ?? [];
        $class         = new NodeFinder()->findFirst(
            new NodeTraverser(new NameResolver())->traverse($nodes),
            static fn (Node $node): bool => $node instanceof Class_ && 'SampleTest' === $node->name?->toString(),
        );
        self::assertInstanceOf(Class_::class, $class);
        $this->class = $class;
    }

    public function testItListsStaticAndConstructorCreatorCallsWithTheirResolvedClass(): void
    {
        self::assertEquals(
            [
                new CreatorCallDto('Acme\App\Support\Database', 'create', 10, 10),
                new CreatorCallDto('Acme\App\Tests\SampleTest', self::MAKE, 11, 11),
                new CreatorCallDto('Acme\App\Tests\SampleTest', self::MAKE, 12, 12),
                new CreatorCallDto('Acme\App\Tests\BaseTest', self::MAKE, 13, 13),
                new CreatorCallDto('Acme\App\Tests\Process', '__construct', 14, 14),
            ],
            $this->scanner->creatorCalls($this->method('testCreates'), $this->class),
        );
    }

    public function testItListsRawCreationSqlOutsideClosures(): void
    {
        self::assertSame([43, 44], $this->scanner->rawCreationLines($this->method('testRaw')));
    }

    public function testItListsTheLinesOfRegistrarCalls(): void
    {
        $method = $this->method('testExits');

        self::assertSame([28], $this->scanner->registrarCallLines($method, 'register_shutdown_function'));
        self::assertSame([29], $this->scanner->registrarCallLines($method, '\Acme\App\Tests\Cleanup::DEFER'));
        self::assertSame([], $this->scanner->registrarCallLines($method, 'Acme\App\Tests\Cleanup::other'));
    }

    public function testItListsTheEndLinesOfReleasingFinallyBlocks(): void
    {
        $method = $this->method('testExits');

        self::assertSame([27], $this->scanner->releasingFinallyEndLines($method, $this->class, false, self::DROP));
        self::assertSame([27], $this->scanner->releasingFinallyEndLines($method, $this->class, false, 'release'));
        self::assertSame([34], $this->scanner->releasingFinallyEndLines($method, $this->class, true, 'missing'));
        self::assertSame([], $this->scanner->releasingFinallyEndLines($method, $this->class, false, 'missing'));
    }

    public function testItDecidesWhetherATeardownHookReleases(): void
    {
        self::assertTrue($this->scanner->hooksRelease($this->class, ['tearDown'], false, self::DROP));
        self::assertTrue($this->scanner->hooksRelease($this->class, ['TEARDOWN'], false, 'Drop'));
        self::assertFalse($this->scanner->hooksRelease($this->class, ['tearDownAfterClass'], false, self::DROP));
        self::assertFalse($this->scanner->hooksRelease($this->class, ['tearDown'], false, 'stop'));
    }

    public function testItReadsWhetherAMethodCarriesAnAttribute(): void
    {
        self::assertTrue($this->scanner->carriesAttribute($this->method(self::MAKE), 'Acme\App\Tests\Marker'));
        self::assertTrue($this->scanner->carriesAttribute($this->method(self::MAKE), '\Acme\App\Tests\Marker'));
        self::assertFalse($this->scanner->carriesAttribute($this->method(self::MAKE), 'Acme\App\Other'));
        self::assertFalse($this->scanner->carriesAttribute($this->method('release'), 'Acme\App\Tests\Marker'));
    }

    private function method(string $name): ClassMethod
    {
        $method = $this->class->getMethod($name);
        self::assertInstanceOf(ClassMethod::class, $method);

        return $method;
    }
}
