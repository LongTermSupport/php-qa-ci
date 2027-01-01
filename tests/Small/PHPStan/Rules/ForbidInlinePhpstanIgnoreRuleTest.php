<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\PHPStan\Rules;

use LTS\PHPQA\PHPStan\Rules\ForbidInlinePhpstanIgnoreRule;
use LTS\PHPQA\PHPStan\Rules\TestCodeDetector;
use PhpParser\ParserFactory;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\NonIgnorableRuleError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ForbidInlinePhpstanIgnoreRule::class)]
#[UsesClass(TestCodeDetector::class)]
#[Small]
final class ForbidInlinePhpstanIgnoreRuleTest extends TestCase
{
    use ScopeStubTrait;

    // Assembled at runtime so this literal does not itself read as a suppression.
    private const string SUPPRESSION = '// @phpstan-ignore-next-line';

    /** The head of a production file; the code under test follows on line 3. */
    private const string HEAD = "<?php\nnamespace App\\Service;\n";

    /** The project root of the file being read, removed after each test. */
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phpqaci-inline-ignore-' . bin2hex(random_bytes(6));
        \Safe\mkdir($this->root . '/src', 0o777, true);
        \Safe\mkdir($this->root . '/tests', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/src/Foo.php', '/tests/FooTest.php'] as $file) {
            if (is_file($this->root . $file)) {
                \Safe\unlink($this->root . $file);
            }
        }

        \Safe\rmdir($this->root . '/src');
        \Safe\rmdir($this->root . '/tests');
        \Safe\rmdir($this->root);
    }

    #[Test]
    public function itReadsWholeFiles(): void
    {
        self::assertSame(FileNode::class, new ForbidInlinePhpstanIgnoreRule(new TestCodeDetector('/app'))->getNodeType());
    }

    #[Test]
    public function aSuppressionIsReportedAtItsLineAndCannotItselfBeIgnored(): void
    {
        $errors = $this->errors(self::HEAD . self::SUPPRESSION . "\n\$a = 1;\n");

        self::assertCount(1, $errors);
        self::assertSame(
            'Inline PHPStan suppression annotations are forbidden. Fix the underlying type issue instead '
            . '(use type guards, array shapes, \Safe\ functions, etc.). If truly irreducible, manage via ignoreErrors '
            . 'in phpstan.neon with a specific identifier and path.',
            $errors[0]->getMessage(),
        );
        self::assertSame(ForbidInlinePhpstanIgnoreRule::IDENTIFIER, $errors[0]->getIdentifier());
        self::assertInstanceOf(NonIgnorableRuleError::class, $errors[0]);
        self::assertInstanceOf(LineRuleError::class, $errors[0]);
        self::assertSame(3, $errors[0]->getLine());
    }

    /** A comment need not belong to a statement. */
    #[Test]
    public function aSuppressionBesideAnArrayItemOrAnArgumentIsReported(): void
    {
        $code = self::HEAD . "\$a = [\n    1, " . self::SUPPRESSION . "\n];\nfoo(\n    /** @phpstan-ignore argument.type */\n    \$a,\n);\n";

        $lines = [];
        foreach ($this->errors($code) as $error) {
            self::assertInstanceOf(LineRuleError::class, $error);
            $lines[] = $error->getLine();
        }

        self::assertSame([4, 7], $lines);
    }

    #[Test]
    #[DataProvider('silent')]
    public function nothingElseIsReported(string $code): void
    {
        self::assertSame([], $this->errors($code));
    }

    /** @return iterable<string, array{string}> */
    public static function silent(): iterable
    {
        yield 'an ordinary comment' => [self::HEAD . "// why\n\$a = 1;\n"];

        yield 'the words in a string' => [self::HEAD . "\$a = '" . self::SUPPRESSION . "';\n"];

        yield 'a tests namespace' => ["<?php\nnamespace App\\FunctionalTests;\n" . self::SUPPRESSION . "\n"];

        yield 'the QaConfig namespace' => ["<?php\nnamespace QaConfig;\n" . self::SUPPRESSION . "\n"];

        yield 'below the QaConfig namespace' => ["<?php\nnamespace QaConfig\\Rules;\n" . self::SUPPRESSION . "\n"];
    }

    /** Only `QaConfig` and what is below it is exempt, not every name starting with those letters. */
    #[Test]
    #[DataProvider('checked')]
    public function aNamespaceThatOnlyResemblesAnExemptOneIsReported(string $namespace): void
    {
        self::assertCount(1, $this->errors("<?php\nnamespace " . $namespace . ";\n" . self::SUPPRESSION . "\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function checked(): iterable
    {
        yield 'QaConfigurator' => ['QaConfigurator'];

        yield 'TestsHelper' => ['App\TestsHelper'];

        yield 'Contests' => ['App\Contests'];
    }

    #[Test]
    public function aFileUnderTheProjectsTestsDirectoryIsSkipped(): void
    {
        self::assertSame([], $this->errors(self::HEAD . self::SUPPRESSION . "\n", '/tests/FooTest.php'));
    }

    /** @return list<IdentifierRuleError> */
    private function errors(string $code, string $file = '/src/Foo.php'): array
    {
        \Safe\file_put_contents($this->root . $file, $code);
        $nodes = new ParserFactory()->createForHostVersion()->parse($code);
        self::assertNotNull($nodes);

        return new ForbidInlinePhpstanIgnoreRule(new TestCodeDetector($this->root))
            ->processNode(new FileNode($nodes), $this->scope($this->root . $file))
        ;
    }

    /** PHPStan gives a whole file no namespace, so the rule reads it from the file's statements. */
    private function scope(string $file): CollectedDataEmitter&DependencyTracker&NodeCallbackInvoker&Scope
    {
        $scope = self::scopeStub();
        $scope->method('getNamespace')->willReturn(null);
        $scope->method('getFile')->willReturn($file);

        return $scope;
    }
}
