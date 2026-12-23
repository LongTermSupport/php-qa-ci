<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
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
 * and starts with `->start()`, on the same local variable, on the same `$this` property in any method,
 * or directly on the construction, unless its command is led by `timeout` with a duration that is not
 * zero. That bounds the child's lifetime independently of its starter. A command that is not a
 * literal, or is wrapped in a shell, cannot be shown to be bounded and is flagged.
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

    /** The Process factory that takes a shell command line. */
    private const string SHELL_LINE_CONSTRUCTOR = 'fromShellCommandline';

    /** The program that bounds a child's lifetime. */
    private const string BOUND_COMMAND = 'timeout';

    /** The name of the command argument of Process and fromShellCommandline. */
    private const string COMMAND_ARGUMENT = 'command';

    /** The method that starts a process in the background. */
    private const string START_METHOD = 'start';

    /** The `timeout` options whose value is the next argument, so that value is not the duration. */
    private const array OPTIONS_WITH_A_VALUE = ['-k', '--kill-after', '-s', '--signal'];

    /** A duration that means no limit: zero, with an optional fraction and unit. */
    private const string NO_LIMIT_PATTERN = '/^0+(?:\.0+)?[smhd]?$/';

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
        /** @var list<array{node: New_|StaticCall, method: string}> $started */
        $started = [];
        /** @var list<array{property: string, node: New_|StaticCall, method: string}> $builtOnProperties */
        $builtOnProperties = [];
        $startedProperties = [];

        foreach ($node->getMethods() as $method) {
            $methodName = $method->name->toString();
            $statements = $method->stmts ?? [];
            // A local variable is named within its method; a `$this` property is named across the class.
            $builtOnLocals = [];
            $startedLocals = [];

            foreach (new NodeFinder()->findInstanceOf($statements, Assign::class) as $assignment) {
                $construction = $this->asProcessConstruction($assignment->expr);
                if (null === $construction) {
                    continue;
                }

                $local = $this->localName($assignment->var);
                if (null !== $local) {
                    $builtOnLocals[] = ['local' => $local, 'node' => $construction, 'method' => $methodName];
                }

                $property = $this->propertyName($assignment->var);
                if (null !== $property) {
                    $builtOnProperties[] = ['property' => $property, 'node' => $construction, 'method' => $methodName];
                }
            }

            foreach (new NodeFinder()->findInstanceOf($statements, MethodCall::class) as $call) {
                if (!$call->name instanceof Identifier || self::START_METHOD !== $call->name->toString()) {
                    continue;
                }

                $construction = $this->asProcessConstruction($call->var);
                if ($construction instanceof Expr) {
                    $started[] = ['node' => $construction, 'method' => $methodName];
                }

                $startedLocals[]     = $this->localName($call->var);
                $startedProperties[] = $this->propertyName($call->var);
            }

            foreach ($builtOnLocals as $built) {
                if (\in_array($built['local'], $startedLocals, true)) {
                    $started[] = $built;
                }
            }
        }

        foreach ($builtOnProperties as $built) {
            if (\in_array($built['property'], $startedProperties, true)) {
                $started[] = $built;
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
            && self::SHELL_LINE_CONSTRUCTOR === $expression->name->toString()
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
            $words[] = $item->value instanceof String_ ? $item->value->value : self::UNKNOWN_WORD;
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
        if (self::BOUND_COMMAND !== basename($words[0] ?? self::UNKNOWN_WORD)) {
            return null;
        }

        $skipNext = false;

        foreach (\array_slice($words, 1) as $word) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }

            if (str_starts_with($word, '-')) {
                $skipNext = \in_array($word, self::OPTIONS_WITH_A_VALUE, true);

                continue;
            }

            return $word;
        }

        return null;
    }
}
