<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use Generator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\While_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A child process started in the background is stopped by its starter, in a `finally` or a tear-down.
 * When the starter is killed (a mutation-test timeout, an out-of-memory kill, a cancelled run) that
 * stop never runs, and a child that is idle, such as a test web server started with `php -S`, is not
 * stopped by the broken pipe either: it outlives the run, is adopted by init and runs until the host
 * is rebooted. `phpqaci.processStopOnThrow` covers the starter that throws; this covers the one that
 * is killed.
 *
 * Flags a `Process` that the class builds (`new Process(...)` or `Process::fromShellCommandline(...)`)
 * and starts with `->start()`, on the same local variable while it may still hold it, on the same
 * `$this` property in any method, or on the construction, through any chain of calls, unless its
 * command is led by `timeout` (or `gtimeout`) with a duration that is not zero. That bounds the child's lifetime
 * independently of its starter. A command that is not a literal, or is wrapped in a shell, cannot be
 * shown to be bounded and is flagged.
 *
 * Applies to all code, not only tests: a child left running is the same defect wherever it is started.
 *
 * See: docs/phpstan-rules/forbid-unbounded-started-process.md
 *
 * @internal
 *
 * @implements Rule<ClassLike>
 */
final readonly class ForbidUnboundedStartedProcessRule implements Rule
{
    /** The stable identifier every finding of this rule carries. */
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.unboundedStartedProcess';

    /** The message every finding carries; the placeholder is the method that builds the process. */
    public const string MESSAGE = 'A Process started in the background has no lifetime bound of its own (%s): if the starting process is killed, '
        . 'the child outlives the run. Lead the command with `timeout`. See: ' . self::IDENTIFIER;

    /** The short name of Symfony's Process class. */
    private const string PROCESS_CLASS_NAME = 'Process';

    /** The Process factory that takes a shell command line, in lower case. */
    private const string SHELL_LINE_CONSTRUCTOR = 'fromshellcommandline';

    /** The names of the program that bounds a child's lifetime; Homebrew's coreutils prefixes a `g`. */
    private const array BOUND_COMMANDS = ['timeout', 'gtimeout'];

    /** The name of the command argument of Process and fromShellCommandline. */
    private const string COMMAND_ARGUMENT = 'command';

    /** The method that starts a process in the background, in lower case. */
    private const string START_METHOD = 'start';

    /** Marks an assignment that may not take effect. */
    private const string CONDITIONAL_ASSIGNMENT = 'conditional';

    /** Marks a block that may run again. */
    private const string LOOP_BLOCK = 'loop:';

    /** Marks a closure, which is a scope of its own. */
    private const string CLOSURE_BLOCK = 'closure:';

    /** The sub-nodes whose code may not run when the node holding them does. */
    private const array CONDITIONAL_SUB_NODES = ['stmts', 'if', 'else', 'elseifs', 'cases', 'catches', 'right', 'arms'];

    /**
     * The `timeout` short options whose value is the next argument, alone or closing a bundle, so that
     * value is not the duration.
     */
    private const string SHORT_OPTION_WITH_A_VALUE_PATTERN = '/^-[fpv]*[ks]$/';

    /** The `timeout` long options whose value may be the next argument; an abbreviation names them too. */
    private const array LONG_OPTIONS_WITH_A_VALUE = ['--kill-after', '--signal'];

    /** A duration that means no limit: zero, with an optional fraction and unit. */
    private const string NO_LIMIT_PATTERN = '/^(?:0+(?:\.0*)?|\.0+)[smhd]?$/';

    /** A duration written out in a shell line, where a variable or a quote could hide no limit. */
    private const string SHELL_DURATION_PATTERN = '/^[0-9.]+[smhd]?$/';

    /**
     * Shell syntax that runs a command the leading `timeout` does not cover: an operator, or a
     * substitution (backticks, `$(`, `<(`, `>(`). `>&` and `<&` redirect; `&>` does not in every `sh`.
     */
    private const string SHELL_CONTINUES_PATTERN = '/[;|\n`]|[$<>]\(|(?<![<>])&/';

    /** Stands for a word of the command that is not a literal. */
    private const string UNKNOWN_WORD = '$';

    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    /**
     * @param ClassLike $node
     *
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        /** @var array<int, array{node: New_|StaticCall, method: string}> $started keyed by object id */
        $started = [];
        /** @var list<array{property: string, node: New_|StaticCall, method: string}> $builtOnProperties */
        $builtOnProperties = [];
        $startedProperties = [];

        foreach ($node->getMethods() as $method) {
            $methodName = $method->name->toString();
            // A local variable is named within its method; a `$this` property is named across the class.
            /** @var list<array{local: string, node: New_|StaticCall|null, blocks: array<array-key, string>}> $definitions */
            $definitions = [];
            /** @var list<array{local: string|null, after: int, blocks: array<array-key, string>}> $starts */
            $starts = [];

            foreach ($method->stmts ?? [] as $statement) {
                foreach ($this->inExecutionOrder($statement) as [$step, $blocks]) {
                    if ($step instanceof Assign || $step instanceof AssignRef || $step instanceof Coalesce) {
                        $value        = $this->underlying($step->expr);
                        $construction = $this->asProcessConstruction($value);
                        $property     = $this->propertyName($step->var);
                        if (null !== $property && null !== $construction) {
                            $builtOnProperties[] = ['property' => $property, 'node' => $construction, 'method' => $methodName];
                        }

                        $local = $this->localName($step->var);
                        // `$process = $process->setTimeout(null)` leaves the variable holding what it held.
                        if (null !== $local && $local !== $this->localName($value)) {
                            // `??=` may keep the earlier value, so it never replaces it.
                            $conditional   = $step instanceof Coalesce ? [self::CONDITIONAL_ASSIGNMENT] : [];
                            $definitions[] = ['local' => $local, 'node' => $construction, 'blocks' => [...$blocks, ...$conditional]];
                        }
                    }

                    if ($step instanceof MethodCall && $step->name instanceof Identifier && self::START_METHOD === $step->name->toLowerString()) {
                        $target       = $this->underlying($step->var);
                        $construction = $this->asProcessConstruction($target);
                        if (null !== $construction) {
                            $started[spl_object_id($construction)] = ['node' => $construction, 'method' => $methodName];
                        }

                        $startedProperties[] = $this->propertyName($target);
                        $starts[]            = ['local' => $this->localName($target), 'after' => \count($definitions), 'blocks' => $blocks];
                    }
                }
            }

            foreach ($starts as $start) {
                foreach ($this->reaching($start['local'], $start['after'], $start['blocks'], ...$definitions) as $construction) {
                    $started[spl_object_id($construction)] = ['node' => $construction, 'method' => $methodName];
                }
            }
        }

        foreach ($builtOnProperties as $built) {
            if (\in_array($built['property'], $startedProperties, true)) {
                $started[spl_object_id($built['node'])] = $built;
            }
        }

        $errors = [];
        foreach ($started as $construction) {
            if ($this->isBounded($construction['node'])) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(\sprintf(self::MESSAGE, $construction['method']))
                ->identifier(self::IDENTIFIER)
                ->line($construction['node']->getStartLine())
                ->build()
            ;
        }

        return $errors;
    }

    /**
     * Every node below $node, a child before its parent, which is the order PHP evaluates them in,
     * each with the blocks around it that may not run, or may run again. An anonymous class is left
     * out: the rule is given it as a class of its own.
     *
     * @return Generator<int, array{Node, array<array-key, string>}>
     */
    private function inExecutionOrder(Node $node, string ...$blocks): Generator
    {
        if ($node instanceof ClassLike) {
            return;
        }

        // A closure parameter and a `foreach` value take over a name without an assignment.
        if ($node instanceof FunctionLike) {
            foreach ($node->getParams() as $parameter) {
                yield [$this->takingOver($parameter->var), [...$blocks, self::CLOSURE_BLOCK . spl_object_id($node)]];
            }
        }

        if ($node instanceof Foreach_) {
            yield [$this->takingOver($node->valueVar), [...$blocks, self::LOOP_BLOCK . spl_object_id($node)]];
        }

        foreach (get_object_vars($node) as $name => $subNode) {
            $block = $this->blockOf($node, $name);
            $inner = null === $block ? $blocks : [...$blocks, $block];
            foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof Node) {
                    yield from $this->inExecutionOrder($child, ...$inner);
                }
            }
        }

        yield [$node, $blocks];
    }

    /** The assignment that stands for $variable being given a value that is not a construction. */
    private function takingOver(Expr $variable): Assign
    {
        return new Assign($variable, new ConstFetch(new Name('null')));
    }

    /** The block the sub-node $name of $node opens, or null if it runs exactly when $node does. */
    private function blockOf(Node $node, string $name): ?string
    {
        if ('stmts' === $name && ($node instanceof For_ || $node instanceof Foreach_ || $node instanceof While_ || $node instanceof Do_)) {
            return self::LOOP_BLOCK . spl_object_id($node);
        }

        if ($node instanceof FunctionLike) {
            return self::CLOSURE_BLOCK . spl_object_id($node);
        }

        return \in_array($name, self::CONDITIONAL_SUB_NODES, true) ? \sprintf('%s:%d', $name, spl_object_id($node)) : null;
    }

    /**
     * The constructions the local $local may hold at a start() inside $blocks that follows the first
     * $after definitions. A definition in a block that also holds the start replaces all before it. One
     * that follows the start reaches it on the next pass of a loop they share, unless that loop holds
     * the replacing definition.
     *
     * @param array<array-key, string>                                                           $blocks
     * @param array{local: string, node: New_|StaticCall|null, blocks: array<array-key, string>} ...$definitions
     *
     * @return array<int, New_|StaticCall>
     */
    private function reaching(?string $local, int $after, array $blocks, array ...$definitions): array
    {
        $reaching  = [];
        $replacing = [];

        foreach ($definitions as $position => $definition) {
            if ($definition['local'] !== $local) {
                continue;
            }

            if ($position < $after) {
                if ($definition['blocks'] === \array_slice($blocks, 0, \count($definition['blocks']))) {
                    $reaching  = [];
                    $replacing = $definition['blocks'];
                }

                $reaching[] = $definition['node'];

                continue;
            }

            foreach (array_diff(array_intersect($definition['blocks'], $blocks), $replacing) as $shared) {
                if (str_starts_with($shared, self::LOOP_BLOCK)) {
                    $reaching[] = $definition['node'];
                }
            }
        }

        return array_filter($reaching);
    }

    /** The expression that a chain of method calls, an assignment or a `clone` is made on. */
    private function underlying(Expr $expression): Expr
    {
        while ($expression instanceof MethodCall || $expression instanceof Assign || $expression instanceof Coalesce || $expression instanceof Clone_) {
            $expression = $expression instanceof MethodCall ? $expression->var : $expression->expr;
        }

        return $expression;
    }

    /** The name of a local variable, or null for any other expression. */
    private function localName(Expr $expression): ?string
    {
        return $expression instanceof Variable && \is_string($expression->name) ? $expression->name : null;
    }

    /** The name of a property of `$this`, or null for any other expression. */
    private function propertyName(Expr $expression): ?string
    {
        if (!$expression instanceof PropertyFetch || !$expression->name instanceof Identifier) {
            return null;
        }

        $object = $expression->var;

        return $object instanceof Variable && 'this' === $object->name ? $expression->name->toString() : null;
    }

    private function asProcessConstruction(Expr $expression): New_|StaticCall|null
    {
        if ($expression instanceof New_) {
            return $this->isProcessClass($expression->class) ? $expression : null;
        }

        // `Process::fromShellCommandline(...)` as a callable builds nothing.
        if ($expression instanceof StaticCall
            && $expression->name instanceof Identifier
            && self::SHELL_LINE_CONSTRUCTOR === $expression->name->toLowerString()
            && $this->isProcessClass($expression->class)
            && !$expression->isFirstClassCallable()) {
            return $expression;
        }

        return null;
    }

    private function isProcessClass(Node $class): bool
    {
        return $class instanceof Name && self::PROCESS_CLASS_NAME === $class->getLast();
    }

    private function isBounded(New_|StaticCall $construction): bool
    {
        $command = $this->commandOf($construction);

        if ($command instanceof Array_) {
            return $this->isBoundedArgumentList($command);
        }

        return $command instanceof String_ && $construction instanceof StaticCall && $this->isBoundedShellLine($command->value);
    }

    private function commandOf(New_|StaticCall $construction): ?Expr
    {
        foreach ($construction->getArgs() as $argument) {
            if (null === $argument->name || self::COMMAND_ARGUMENT === $argument->name->toString()) {
                return $argument->value;
            }
        }

        return null;
    }

    private function isBoundedArgumentList(Array_ $command): bool
    {
        $words = [];
        foreach ($command->items as $item) {
            $value = $item->value;
            // Process casts each argument to a string, so a number is the word it is written as.
            $words[] = $value instanceof String_ || $value instanceof Int_ || $value instanceof Float_ ? (string)$value->value : self::UNKNOWN_WORD;
        }

        $duration = $this->durationGivenToTimeout(...$words);

        return null !== $duration && 1 !== \Safe\preg_match(self::NO_LIMIT_PATTERN, $duration);
    }

    private function isBoundedShellLine(string $line): bool
    {
        $line = trim($line);
        if (1 === \Safe\preg_match(self::SHELL_CONTINUES_PATTERN, $line)) {
            return false;
        }

        /** @var list<string> $words */
        $words    = \Safe\preg_split('/\s+/', $line);
        $duration = $this->durationGivenToTimeout(...$words);

        return null !== $duration
            && 1 === \Safe\preg_match(self::SHELL_DURATION_PATTERN, $duration)
            && 1 !== \Safe\preg_match(self::NO_LIMIT_PATTERN, $duration);
    }

    /** The first argument of a leading `timeout` that is not one of its options, or null if there is none. */
    private function durationGivenToTimeout(string ...$words): ?string
    {
        if (!\in_array(basename($words[0] ?? self::UNKNOWN_WORD), self::BOUND_COMMANDS, true)) {
            return null;
        }

        $skipNext = false;

        foreach (\array_slice($words, 1) as $word) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }

            if (str_starts_with($word, '-')) {
                $skipNext = $this->takesTheNextWord($word);

                continue;
            }

            return $word;
        }

        return null;
    }

    private function takesTheNextWord(string $option): bool
    {
        if (1 === \Safe\preg_match(self::SHORT_OPTION_WITH_A_VALUE_PATTERN, $option)) {
            return true;
        }

        // `--` alone ends the options; it abbreviates neither.
        return \strlen($option) > 2
            && array_any(self::LONG_OPTIONS_WITH_A_VALUE, static fn (string $long): bool => str_starts_with($long, $option));
    }
}
