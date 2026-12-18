<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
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

    /** A shell line that begins with `timeout`, its options and a duration. */
    private const string SHELL_BOUND_PATTERN = '/^\s*(?:\S*\/)?timeout\s+(?:-\S+\s+)*(?<duration>[0-9.]+[smhd]?)\s/';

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
        $constructions = [];
        $started       = [];

        foreach ($node->getMethods() as $method) {
            $methodName = $method->name->toString();

            foreach (new NodeFinder()->findInstanceOf($method->stmts ?? [], Assign::class) as $assignment) {
                $construction = $this->asProcessConstruction($assignment->expr);
                $key          = $this->handleKey($assignment->var, $methodName);
                if ($construction instanceof Expr && null !== $key) {
                    $constructions[] = ['key' => $key, 'node' => $construction, 'method' => $methodName];
                }
            }

            foreach (new NodeFinder()->findInstanceOf($method->stmts ?? [], MethodCall::class) as $call) {
                if (!$call->name instanceof Identifier || self::START_METHOD !== $call->name->toString()) {
                    continue;
                }

                $construction = $this->asProcessConstruction($call->var);
                if ($construction instanceof Expr) {
                    $key             = 'direct:' . $construction->getStartFilePos();
                    $constructions[] = ['key' => $key, 'node' => $construction, 'method' => $methodName];
                    $started[$key]   = true;

                    continue;
                }

                $key = $this->handleKey($call->var, $methodName);
                if (null !== $key) {
                    $started[$key] = true;
                }
            }
        }

        $errors = [];
        foreach ($constructions as $construction) {
            if (!\array_key_exists($construction['key'], $started) || $this->isBounded($construction['node'])) {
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
     * A local variable is named within its method; a `$this` property is named across the class.
     */
    private function handleKey(Node $expression, string $methodName): ?string
    {
        if ($expression instanceof Variable && \is_string($expression->name)) {
            return 'variable:' . $methodName . ':' . $expression->name;
        }

        if ($expression instanceof PropertyFetch && $expression->var instanceof Variable && 'this' === $expression->var->name && $expression->name instanceof Identifier) {
            return 'property:' . $expression->name->toString();
        }

        return null;
    }

    private function asProcessConstruction(Node $node): New_|StaticCall|null
    {
        if ($node instanceof New_ && $node->class instanceof Name && self::PROCESS_CLASS_NAME === $node->class->getLast()) {
            return $node;
        }

        if ($node instanceof StaticCall
            && $node->class instanceof Name
            && self::PROCESS_CLASS_NAME === $node->class->getLast()
            && $node->name instanceof Identifier
            && self::SHELL_LINE_CONSTRUCTOR === $node->name->toString()) {
            return $node;
        }

        return null;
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
        foreach ($construction->args as $argument) {
            if (!$argument instanceof Arg) {
                continue;
            }

            if ($argument->name instanceof Identifier ? self::COMMAND_ARGUMENT === $argument->name->toString() : true) {
                return $argument->value;
            }
        }

        return null;
    }

    private function isBoundedArgumentList(Array_ $command): bool
    {
        $items = array_values($command->items);
        $first = $items[0] ?? null;

        if (!$first instanceof ArrayItem || !$first->value instanceof String_ || self::BOUND_COMMAND !== basename($first->value->value)) {
            return false;
        }

        $skipNext = false;

        foreach (\array_slice($items, 1) as $item) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }

            if ($item->value instanceof String_ && str_starts_with($item->value->value, '-')) {
                $skipNext = \in_array($item->value->value, self::OPTIONS_WITH_A_VALUE, true);

                continue;
            }

            return !$item->value instanceof String_ || 1 !== \Safe\preg_match(self::NO_LIMIT_PATTERN, $item->value->value);
        }

        return false;
    }

    private function isBoundedShellLine(string $line): bool
    {
        $matches = [];
        if (1 !== \Safe\preg_match(self::SHELL_BOUND_PATTERN, $line, $matches) || !\is_array($matches) || !\array_key_exists('duration', $matches)) {
            return false;
        }

        return 1 !== \Safe\preg_match(self::NO_LIMIT_PATTERN, $matches['duration']);
    }
}
