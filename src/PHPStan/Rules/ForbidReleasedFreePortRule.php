<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ErrorSuppress;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A "free port" found by listening on port 0, reading the number and closing the
 * socket. Any process can take the port before whoever is given it binds it, so
 * the bind fails, or a readiness probe reaches the other process.
 *
 * WRONG:
 *
 *   $s    = stream_socket_server('tcp://127.0.0.1:0');
 *   $name = stream_socket_get_name($s, false);
 *   fclose($s);                       // released: the number is anybody's
 *
 * RIGHT: the child binds port 0 itself and reports the port it was given.
 *
 * See: docs/phpstan-rules/forbid-released-free-port.md
 *
 * @internal
 *
 * @implements Rule<Node>
 */
final readonly class ForbidReleasedFreePortRule implements Rule
{
    /** The stable identifier every finding of this rule carries. */
    public const string IDENTIFIER = RuleIdentifierInterface::PREFIX . '.releasedFreePort';

    /** What every finding says. */
    public const string MESSAGE = 'This port is read from a socket bound to port 0 and then released, so any process can take it '
        . 'before it is bound again. Let the server bind port 0 itself and report the port it got.';

    /** The functions that set a socket up, read its port or close it, and so do not use it. */
    private const array PASSIVE = [
        'stream_socket_get_name' => true,
        'stream_set_blocking'    => true,
        'is_resource'            => true,
        'fclose'                 => true,
        'socket_bind'            => true,
        'socket_listen'          => true,
        'socket_set_option'      => true,
        'socket_getsockname'     => true,
        'socket_close'           => true,
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // A closure's statements are part of the function around it, which is read as a whole.
        if (!$node instanceof ClassMethod && !$node instanceof Function_) {
            return [];
        }

        $finder  = new NodeFinder();
        $stmts   = $node->getStmts() ?? [];
        // A first-class callable, fclose(...), calls nothing and has no arguments to read.
        $calls = array_filter(
            $finder->findInstanceOf($stmts, FuncCall::class),
            static fn (FuncCall $call): bool => !$call->isFirstClassCallable(),
        );
        $assigns = $finder->findInstanceOf($stmts, Assign::class);
        $errors  = [];
        foreach ($calls as $call) {
            $socket = $this->portZeroSocket($call, $assigns, $scope);
            if (null === $socket || !$this->isOnlyReadAndClosed($socket, $stmts, $calls)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(self::MESSAGE)
                ->identifier(self::IDENTIFIER)
                ->line($call->getStartLine())
                ->build()
            ;
        }

        return $errors;
    }

    /**
     * The variable holding a socket this call binds to port 0, or null.
     *
     * @param array<array-key, Assign> $assigns
     */
    private function portZeroSocket(FuncCall $call, array $assigns, Scope $scope): ?string
    {
        $function = $this->functionName($call);
        $args     = $call->getArgs();
        if (!isset($args[0])) {
            return null;
        }

        if ('stream_socket_server' === $function) {
            if (!$this->endsInPortZero($args[0]->value, $scope)) {
                return null;
            }

            foreach ($assigns as $assign) {
                $value = $assign->expr instanceof ErrorSuppress ? $assign->expr->expr : $assign->expr;
                if ($value === $call && $assign->var instanceof Variable && \is_string($assign->var->name)) {
                    return $assign->var->name;
                }
            }

            return null;
        }

        // The port defaults to 0.
        $onPortZero = !isset($args[2]) || [0] === $scope->getType($args[2]->value)->getConstantScalarValues();
        $socket     = $args[0]->value;

        return 'socket_bind' === $function && $onPortZero && $socket instanceof Variable && \is_string($socket->name)
            ? $socket->name
            : null;
    }

    /** Whether the address, or the last part of a concatenated one, is known to end in ":0". */
    private function endsInPortZero(Expr $address, Scope $scope): bool
    {
        while ($address instanceof Expr\BinaryOp\Concat) {
            $address = $address->right;
        }

        return array_any($scope->getType($address)->getConstantStrings(), static fn (\PHPStan\Type\Constant\ConstantStringType $string): bool => str_ends_with($string->getValue(), ':0'));
    }

    /**
     * Whether the port is read and the socket closed, with nothing else done with the socket:
     * every mention of it is where it is assigned, a passive call's argument or a failure check.
     *
     * @param array<array-key, Node\Stmt> $stmts
     * @param array<array-key, FuncCall>  $calls
     */
    private function isOnlyReadAndClosed(string $socket, array $stmts, array $calls): bool
    {
        $finder   = new NodeFinder();
        $expected = [];
        $done     = [];
        foreach ($calls as $call) {
            $function = $this->functionName($call);
            if (!\array_key_exists($function, self::PASSIVE)) {
                continue;
            }

            $args = $call->getArgs();
            foreach ($args as $arg) {
                $expected[] = $arg->value;
            }

            // socket_getsockname() reads a port only when given somewhere to put one.
            if (isset($args[0]) && $this->isSocket($args[0]->value, $socket) && ('socket_getsockname' !== $function || isset($args[2]))) {
                $done[$function] = true;
            }
        }

        foreach ($finder->find($stmts, static fn (Node $node): bool => true) as $node) {
            if ($node instanceof Assign) {
                $expected[] = $node->var;
            } elseif ($node instanceof BooleanNot || $node instanceof Instanceof_) {
                $expected[] = $node->expr;
            } elseif ($node instanceof Identical || $node instanceof NotIdentical || $node instanceof Equal
                                                 || $node instanceof NotEqual || $node instanceof BooleanOr || $node instanceof LogicalOr
            ) {
                $expected[] = $node->left;
                $expected[] = $node->right;
            }
        }

        foreach ($finder->findInstanceOf($stmts, Variable::class) as $mention) {
            if ($this->isSocket($mention, $socket) && !\in_array($mention, $expected, true)) {
                return false;
            }
        }

        return isset($done['stream_socket_get_name'], $done['fclose']) || isset($done['socket_getsockname'], $done['socket_close']);
    }

    private function isSocket(Expr $expr, string $socket): bool
    {
        return $expr instanceof Variable && $socket === $expr->name;
    }

    /** The called function's name, lower case, a Safe\ wrapper named as what it wraps; empty when dynamic. */
    private function functionName(FuncCall $call): string
    {
        if (!$call->name instanceof Name) {
            return '';
        }

        $name = strtolower($call->name->toString());

        return str_starts_with($name, 'safe\\') ? substr($name, 5) : $name;
    }
}
