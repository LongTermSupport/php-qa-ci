<?php

declare(strict_types=1);

namespace LTS\PHPQA\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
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

    /** The functions that only read a socket's port, set it up or close it. */
    private const array PASSIVE = [
        'stream_socket_get_name' => true,
        'fclose'                 => true,
        'socket_bind'            => true,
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

        $finder = new NodeFinder();
        $stmts  = $node->getStmts() ?? [];
        $calls  = $finder->findInstanceOf($stmts, FuncCall::class);
        $errors = [];
        foreach ($calls as $call) {
            $socket = $this->portZeroSocket($call, $finder->findInstanceOf($stmts, Assign::class), $scope);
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
     * @param array<Assign> $assigns
     */
    private function portZeroSocket(FuncCall $call, array $assigns, Scope $scope): ?string
    {
        $function = $this->functionName($call);
        $args     = $call->getArgs();
        if ('stream_socket_server' === $function && isset($args[0])) {
            foreach ($scope->getType($args[0]->value)->getConstantStrings() as $address) {
                if (!str_ends_with($address->getValue(), ':0')) {
                    continue;
                }

                foreach ($assigns as $assign) {
                    if ($assign->expr === $call && $assign->var instanceof Variable && \is_string($assign->var->name)) {
                        return $assign->var->name;
                    }
                }
            }
        }

        if ('socket_bind' !== $function || !isset($args[0])) {
            return null;
        }

        // The port defaults to 0.
        $onPortZero = !isset($args[2]) || [0] === $scope->getType($args[2]->value)->getConstantScalarValues();
        $socket     = $args[0]->value;

        return $onPortZero && $socket instanceof Variable && \is_string($socket->name) ? $socket->name : null;
    }

    /**
     * Whether the port is read and the socket closed, with nothing else done with the socket.
     *
     * @param array<Node\Stmt> $stmts
     * @param array<FuncCall>  $calls
     */
    private function isOnlyReadAndClosed(string $socket, array $stmts, array $calls): bool
    {
        $isSocket = static fn (?Node $expr): bool => $expr instanceof Variable && $socket === $expr->name;
        $done     = [];
        foreach ($calls as $call) {
            foreach ($call->getArgs() as $arg) {
                if (!$isSocket($arg->value)) {
                    continue;
                }

                $function = $this->functionName($call);
                if (!\array_key_exists($function, self::PASSIVE)) {
                    return false;
                }

                $done[$function] = true;
            }
        }

        $handedOn = new NodeFinder()->findFirst($stmts, static fn (Node $node): bool => match (true) {
            $node instanceof Return_, $node instanceof Assign => $isSocket($node->expr),
            $node instanceof ArrayItem                        => $isSocket($node->value),
            default                                           => false,
        });

        return !$handedOn instanceof Node
            && (isset($done['stream_socket_get_name'], $done['fclose']) || isset($done['socket_getsockname'], $done['socket_close']));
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
