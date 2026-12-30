<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Small\Arkitect;

use ArrayObject;
use LTS\PHPQA\Arkitect\ArkitectRuleDump;
use LTS\PHPQA\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * What the child process says about an entry config, with a stand-in for
 * arkitect's Config. The run against the phar is
 * tests/Large/Arkitect/ActiveRulesListerArkitectTest.php.
 *
 * @internal
 */
#[CoversClass(ArkitectRuleDump::class)]
#[Small]
final class ArkitectRuleDumpTest extends TestCase
{
    private const string ENTRY = 'entry.php';

    private TempDir $dir;

    protected function setUp(): void
    {
        $this->dir = TempDir::create('phpqa-arkdump');
    }

    protected function tearDown(): void
    {
        $this->dir->remove();
    }

    #[Test]
    public function aRuleIsDescribedByItsBecauseClauseAndItsExpressions(): void
    {
        $expression = new class {
            /** @var list<string> */
            private array $namespaces = ['App\Controller'];

            private int $depth = 2;

            public function read(): string
            {
                return $this->namespaces[0] . $this->depth;
            }
        };
        $rule = $this->rule('controllers are found', $expression);

        $described = ArkitectRuleDump::describe($rule, $rule);

        self::assertCount(1, $described, 'one rule added to two class sets is one rule');
        self::assertSame('controllers are found', $described[0]['because']);
        self::assertStringEndsWith('(["App\Controller"], 2)', $described[0]['that'][0]);
        self::assertSame($described[0]['that'], $described[0]['should']);
    }

    #[Test]
    public function argumentsAreWrittenByTheirKindAndOnlyFromTheInstance(): void
    {
        $expression = new class {
            /** @var array<array-key, mixed> */
            private array $lists = [['a', 'b'], 'c'];

            private bool $flag = true;

            private ?object $other = null;

            private string $unset;

            private static string $shared = 'not an argument';

            public function fill(): string
            {
                $this->unset ??= '';

                return self::$shared . $this->unset . $this->flag . \count($this->lists);
            }

            public function prepare(): void
            {
                $this->other = new ArrayObject();
            }

            public function other(): ?object
            {
                return $this->other;
            }
        };
        $expression->prepare();

        $described = ArkitectRuleDump::describe($this->rule('why', $expression, new stdClass()));

        self::assertCount(2, $described[0]['that']);
        self::assertStringEndsWith('([["a", "b"], "c"], true, ArrayObject)', $described[0]['that'][0]);
        self::assertSame('stdClass', $described[0]['that'][1]);
    }

    #[Test]
    public function aRuleOfAnUnknownShapeIsStillListed(): void
    {
        $rule = new class {
        };

        $described = ArkitectRuleDump::describe($rule);

        self::assertNull($described[0]['because']);
        self::assertSame($rule::class, $described[0]['class']);
        self::assertSame([], $described[0]['that']);
    }

    #[Test]
    public function somethingThatIsNotAnExpressionCollectionDescribesNothing(): void
    {
        $rule = new class {
            private string $thats = 'text';

            private readonly object $shoulds;

            public function __construct()
            {
                $this->shoulds = new class {
                    private string $expressions = 'text';

                    public function read(): string
                    {
                        return $this->expressions;
                    }
                };
            }

            /** @return array{string, object} */
            public function parts(): array
            {
                return [$this->thats, $this->shoulds];
            }
        };

        $described = ArkitectRuleDump::describe($rule);

        self::assertSame([], $described[0]['that']);
        self::assertSame([], $described[0]['should']);
    }

    #[Test]
    public function theAnswerIsTheMarkerAndEveryRuleOfEveryClassSetTheEntryConfigAdds(): void
    {
        $entry = $this->dir->write(self::ENTRY, "<?php\n\nreturn static fn (object \$config) => \$config->add();\n");
        $first = $this->rule('first');
        $last  = $this->rule('last');

        $answer = ArkitectRuleDump::answer($this->config([$this->classSet($first), $this->classSet($last)]), $entry);

        self::assertStringStartsWith(ArkitectRuleDump::MARKER, $answer);
        self::assertSame(
            ArkitectRuleDump::describe($first, $last),
            \Safe\json_decode(substr($answer, \strlen(ArkitectRuleDump::MARKER)), true),
        );
    }

    #[Test]
    public function anEntryConfigThatReturnsNoClosureFailsLoudly(): void
    {
        $entry = $this->dir->write(self::ENTRY, "<?php\n\nreturn 'nothing';\n");

        $this->expectExceptionObject(new RuntimeException($entry . ' does not return a closure taking the arkitect Config.'));

        ArkitectRuleDump::answer($this->config([]), $entry);
    }

    #[Test]
    #[DataProvider('provideAnUnreadableAnswer')]
    public function anApiThatDoesNotAnswerWithObjectsFailsLoudly(mixed $classSets, string $message): void
    {
        $entry  = $this->dir->write(self::ENTRY, "<?php\n\nreturn static fn (object \$config) => \$config->add();\n");
        $config = $this->config($classSets);

        $this->expectExceptionObject(new RuntimeException($config::class . $message));

        ArkitectRuleDump::answer($config, $entry);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function provideAnUnreadableAnswer(): iterable
    {
        yield 'not a list' => ['nothing', '::getClassSetRules() did not return a list.'];

        yield 'not objects' => [['text'], '::getClassSetRules() returned a non-object.'];
    }

    #[Test]
    public function aConfigWithoutTheGetterFailsLoudly(): void
    {
        $entry = $this->dir->write(self::ENTRY, "<?php\n\nreturn static fn (object \$config): object => \$config;\n");

        $this->expectExceptionObject(new RuntimeException('stdClass::getClassSetRules() did not return a list.'));

        ArkitectRuleDump::answer(new stdClass(), $entry);
    }

    private function config(mixed $classSets): object
    {
        return new readonly class($classSets) {
            public function __construct(private mixed $classSets)
            {
            }

            public function add(): void
            {
            }

            public function getClassSetRules(): mixed
            {
                return $this->classSets;
            }
        };
    }

    private function classSet(object ...$rules): object
    {
        return new readonly class(array_values($rules)) {
            /** @param list<object> $rules */
            public function __construct(private array $rules)
            {
            }

            /** @return list<object> */
            public function getRules(): array
            {
                return $this->rules;
            }
        };
    }

    private function rule(string $because, object ...$expressions): object
    {
        $collection = new readonly class(array_values($expressions)) {
            /** @param list<object> $expressions */
            public function __construct(private array $expressions)
            {
            }

            /** @return list<object> */
            public function all(): array
            {
                return $this->expressions;
            }
        };

        return new readonly class($because, $collection) {
            private object $shoulds;

            public function __construct(private string $because, private object $thats)
            {
                $this->shoulds = $thats;
            }

            /** @return array{string, object, object} */
            public function parts(): array
            {
                return [$this->because, $this->thats, $this->shoulds];
            }
        };
    }
}
